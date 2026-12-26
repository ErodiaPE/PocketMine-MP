<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\world\format\io\leveldb;

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\timings\Timings;
use pocketmine\utils\Filesystem;
use pocketmine\utils\Random;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\World;
use pocketmine\world\WorldCreationOptions;
use pocketmine\world\WorldTimings;
use Symfony\Component\Filesystem\Path;
use function array_keys;
use function bin2hex;
use function chr;
use function random_bytes;
use function sys_get_temp_dir;

final class PartialSaveTest extends TestCase{
	private string $path;
	private LevelDB $provider;

	protected function setUp() : void{
		$this->path = Path::join(sys_get_temp_dir(), "pmmp-partial-save-" . bin2hex(random_bytes(8)));
		LevelDB::generate($this->path, "test", WorldCreationOptions::create());
		$this->provider = new LevelDB($this->path, new \SimpleLogger());
	}

	protected function tearDown() : void{
		$this->provider->close();
		Filesystem::recursiveUnlink($this->path);
	}

	private function save(Chunk $chunk) : void{
		$revisions = $chunk->getBlockRevisions();
		$this->provider->saveChunk(0, 0, new ChunkData($chunk->getSubChunks(), true, [], [], $chunk->getUnsavedSubChunks()), $chunk->getTerrainDirtyFlags());
		$chunk->clearTerrainDirtyFlags();
		$chunk->setSavedBlockRevisions($revisions);
	}

	private function load() : Chunk{
		$data = $this->provider->loadChunk(0, 0)?->getData();
		self::assertNotNull($data);
		$chunk = new Chunk($data->getSubChunks(), $data->isPopulated());
		$chunk->clearTerrainDirtyFlags();
		$chunk->setSavedBlockRevisions($chunk->getBlockRevisions());
		return $chunk;
	}

	public function testRandomChangesAreAllSaved() : void{
		$random = new Random(4321);
		$states = [VanillaBlocks::AIR()->getStateId(), VanillaBlocks::STONE()->getStateId(), VanillaBlocks::DIRT()->getStateId(), VanillaBlocks::GRASS()->getStateId()];
		$expected = [];
		$chunk = new Chunk([], true);
		for($round = 0; $round < 150; ++$round){
			for($i = $random->nextBoundedInt(6); $i > 0; --$i){
				$x = $random->nextBoundedInt(3);
				$y = $random->nextRange(-64, 319);
				$z = $random->nextBoundedInt(3);
				$state = $states[$random->nextBoundedInt(4)];
				if($random->nextBoundedInt(8) === 0){ //replaces the whole subchunk
					$chunk->setSubChunk($y >> 4, null);
					foreach(array_keys($expected) as $key){
						[, $oldY] = $expected[$key];
						if(($oldY >> 4) === ($y >> 4)){
							$expected[$key][3] = $states[0];
						}
					}
				}
				$chunk->setBlockStateId($x, $y, $z, $state);
				$expected["$x $y $z"] = [$x, $y, $z, $state];
				if($random->nextBoundedInt(5) === 0){
					$chunk->collectGarbage();
				}
			}
			$this->save($chunk);
			$loaded = $this->load();
			foreach($expected as [$x, $y, $z, $state]){
				self::assertSame($state, $loaded->getBlockStateId($x, $y, $z), "Round $round: wrong block at $x $y $z");
			}
			if($random->nextBoundedInt(4) === 0){
				$chunk = $loaded;
			}
		}
	}

	public function testOnlyChangedSubChunksAreWritten() : void{
		$chunk = new Chunk([], true);
		$stone = VanillaBlocks::STONE()->getStateId();
		$chunk->setBlockStateId(0, 0, 0, $stone);
		$chunk->setBlockStateId(0, 100, 0, $stone);
		$this->save($chunk);
		self::assertSame([], $chunk->getUnsavedSubChunks());

		$chunk->setBlockStateId(1, 100, 0, $stone);
		self::assertSame([6], array_keys($chunk->getUnsavedSubChunks()));
		$this->save($chunk);

		$chunk->setBlockStateId(1, 0, 0, $stone);
		$chunk->setTerrainDirty();
		self::assertCount(Chunk::MAX_SUBCHUNKS, $chunk->getUnsavedSubChunks());

		//external code which has the layers can change them without telling anyone
		$this->save($chunk);
		$chunk->getSubChunk(0)->getBlockLayers()[0]->set(5, 5, 5, $stone);
		self::assertSame([0], array_keys($chunk->getUnsavedSubChunks()));
		self::assertCount(Chunk::MAX_SUBCHUNKS, (clone $chunk)->getUnsavedSubChunks());
	}

	public function testExternalDatabaseAccessSavesEverything() : void{
		$chunk = new Chunk([], true);
		$stone = VanillaBlocks::STONE()->getStateId();
		$chunk->setBlockStateId(0, 0, 0, $stone);
		$this->save($chunk);
		$this->provider->getDatabase()->delete(LevelDB::chunkIndex(0, 0) . ChunkDataKey::SUBCHUNK . chr(0));
		$chunk->setBlockStateId(0, 100, 0, $stone);
		$this->save($chunk);
		self::assertSame($stone, $this->load()->getBlockStateId(0, 0, 0));
	}

	public function testAutoSaveInBackground() : void{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$set = fn(string $name, mixed $value) => (new \ReflectionProperty(World::class, $name))->setValue($world, $value);
		$set("provider", $this->provider);
		$set("folderName", "test");
		Timings::init();
		$set("timings", new WorldTimings($world));
		$save = new \ReflectionMethod(World::class, "internalSaveChunks");
		$confirm = new \ReflectionMethod(World::class, "confirmAutoSave");
		$unconfirmed = new \ReflectionProperty(World::class, "unconfirmedChunks");

		$chunks = [];
		for($x = 0; $x < 40; ++$x){
			$chunks[World::chunkHash($x, 0)] = new Chunk([], true);
		}
		$set("chunks", $chunks);
		$random = new Random(77);
		$states = [VanillaBlocks::STONE()->getStateId(), VanillaBlocks::DIRT()->getStateId()];
		$expected = [];
		for($round = 0; $round < 60; ++$round){
			for($x = 0; $x < 40; ++$x){
				$y = $random->nextRange(-64, 319);
				$expected[$x][$y] = $states[$round & 1];
				$chunks[World::chunkHash($x, 0)]->setBlockStateId(1, $y, 1, $states[$round & 1]);
			}
			$save->invoke($world, $round % 7 === 6);
			$confirm->invoke($world);
			//a chunk can be read while others are still being written
			$x = $random->nextBoundedInt(40);
			$data = $this->provider->loadChunk($x, 0)?->getData();
			self::assertNotNull($data);
			foreach($expected[$x] as $y => $state){
				self::assertSame($state, $data->getSubChunks()[$y >> 4]->getBlockStateId(1, $y & 15, 1));
			}
		}
		$chunk = $chunks[World::chunkHash(0, 0)];
		$unconfirmed->setValue($world, [World::chunkHash(0, 0) => $chunk]);
		$save->invoke($world, true);
		self::assertSame([], $unconfirmed->getValue($world));
		self::assertFalse($chunk->isTerrainDirty());
	}

	public function testStateCheckFollowsChanges() : void{
		$subChunk = new SubChunk(0, [], new PalettedBlockArray(0));
		self::assertFalse($subChunk->mayContainStates([5 => true], 1));
		$subChunk->setBlockStateId(0, 0, 0, 5);
		self::assertTrue($subChunk->mayContainStates([5 => true], 1));
		self::assertFalse($subChunk->mayContainStates([6 => true], 2));
		self::assertTrue($subChunk->mayContainStates([5 => true], 1));

		//garbage collection removes the first layer, so the second one takes its place
		$subChunk = new SubChunk(0, [new PalettedBlockArray(0), new PalettedBlockArray(5)], new PalettedBlockArray(0));
		self::assertFalse($subChunk->mayContainStates([5 => true], 1));
		$subChunk->collectGarbage();
		self::assertTrue($subChunk->mayContainStates([5 => true], 1));
	}
}
