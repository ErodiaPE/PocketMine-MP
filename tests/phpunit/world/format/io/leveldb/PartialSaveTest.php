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
use pocketmine\block\tile\Chest;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Vector3;
use pocketmine\timings\Timings;
use pocketmine\utils\Filesystem;
use pocketmine\utils\Random;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\FastChunkSerializer;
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

	/** @param array<int, Chunk> $chunks */
	private function createWorld(array $chunks) : World{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(World::class, "provider"))->setValue($world, $this->provider);
		(new \ReflectionProperty(World::class, "folderName"))->setValue($world, "test");
		Timings::init();
		(new \ReflectionProperty(World::class, "timings"))->setValue($world, new WorldTimings($world));
		(new \ReflectionProperty(World::class, "chunks"))->setValue($world, $chunks);
		return $world;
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

	public function testCacheSaturationKeepsOldEntriesAndUnloadingFreesASlot() : void{
		$limit = 16384;
		$data = new ChunkData([], true, [], []);
		for($x = 0; $x <= $limit; ++$x){
			$this->provider->saveChunk($x, 0, $data, Chunk::DIRTY_FLAGS_NONE);
		}
		self::assertTrue($this->provider->flushAsyncWrites());
		self::assertTrue($this->provider->canSkipEmptyChunkSave(0, 0, true));
		self::assertTrue($this->provider->canSkipEmptyChunkSave($limit - 1, 0, true));
		self::assertFalse($this->provider->canSkipEmptyChunkSave($limit, 0, true));

		$world = $this->createWorld([World::chunkHash(0, 0) => new Chunk([], true)]);
		self::assertTrue($world->unloadChunk(0, 0, safe: false, trySave: false));
		self::assertFalse($this->provider->canSkipEmptyChunkSave(0, 0, true));
		self::assertTrue($this->provider->canSkipEmptyChunkSave($limit - 1, 0, true));
		$this->provider->saveChunk($limit, 0, $data, Chunk::DIRTY_FLAGS_NONE);
		self::assertTrue($this->provider->flushAsyncWrites());
		self::assertTrue($this->provider->canSkipEmptyChunkSave($limit, 0, true));
	}

	public function testAutoSavePersistsChangesAfterCleanPass() : void{
		$chunk = new Chunk([], true);
		$world = $this->createWorld([World::chunkHash(0, 0) => $chunk]);
		$save = new \ReflectionMethod(World::class, "internalSaveChunks");
		$confirm = new \ReflectionMethod(World::class, "confirmAutoSave");
		$world->saveChunks();
		self::assertTrue($this->provider->canSkipEmptyChunkSave(0, 0, true));
		$save->invoke($world, false);
		$confirm->invoke($world);

		$stone = VanillaBlocks::STONE()->getStateId();
		$chunk->setBlockStateId(1, -17, 15, $stone);
		$save->invoke($world, false);
		self::assertTrue($this->provider->flushAsyncWrites());
		$confirm->invoke($world);
		self::assertSame($stone, $this->load()->getBlockStateId(1, -17, 15));

		$chunk->setPopulated(false);
		$chunk->clearTerrainDirtyFlags(); //exercise the population check with unchanged block and biome data
		self::assertFalse($this->provider->canSkipEmptyChunkSave(0, 0, false));
		$save->invoke($world, false);
		self::assertTrue($this->provider->flushAsyncWrites());
		$confirm->invoke($world);
		self::assertFalse($this->load()->isPopulated());
		self::assertTrue($this->provider->canSkipEmptyChunkSave(0, 0, false));

		$this->provider->getDatabase()->delete(LevelDB::chunkIndex(0, 0) . ChunkDataKey::NEW_VERSION);
		self::assertFalse($this->provider->canSkipEmptyChunkSave(0, 0, false));
		self::assertNull($this->provider->loadChunk(0, 0));
		$save->invoke($world, false);
		self::assertTrue($this->provider->flushAsyncWrites());
		$loaded = $this->load();
		self::assertSame($stone, $loaded->getBlockStateId(1, -17, 15));
		self::assertFalse($loaded->isPopulated());
	}

	public function testBudgetedAutoSaveResumesAndForcedSaveDrains() : void{
		$chunks = [];
		for($x = 0; $x < 4; ++$x){
			$chunks[World::chunkHash($x, 0)] = new Chunk([], true);
		}
		$world = $this->createWorld($chunks);
		(new \ReflectionProperty(World::class, "autoSaveBudgetNs"))->setValue($world, 1);
		$save = new \ReflectionMethod(World::class, "internalSaveChunks");
		$confirm = new \ReflectionMethod(World::class, "confirmAutoSave");
		$deferred = new \ReflectionProperty(World::class, "deferredAutoSave");
		$save->invoke($world, false);
		$queue = $deferred->getValue($world);
		self::assertIsArray($queue);
		self::assertCount(3, $queue);
		$stone = VanillaBlocks::STONE()->getStateId();
		$chunks[World::chunkHash(3, 0)]->setBlockStateId(1, 2, 3, $stone);
		$this->provider->flushAsyncWrites();
		$confirm->invoke($world);
		$save->invoke($world, false, true);
		$queue = $deferred->getValue($world);
		self::assertIsArray($queue);
		self::assertCount(2, $queue);
		self::assertSame($stone, $this->provider->loadChunk(3, 0)?->getData()->getSubChunks()[0]->getBlockStateId(1, 2, 3));
		self::assertTrue($world->unloadChunk(2, 0, safe: false, trySave: false));
		$queue = $deferred->getValue($world);
		self::assertIsArray($queue);
		self::assertCount(1, $queue);
		$world->saveChunks();
		self::assertSame([], $deferred->getValue($world));
		self::assertNotNull($this->provider->loadChunk(1, 0));
		self::assertNull($this->provider->loadChunk(2, 0));
	}

	private function deferChunk(Chunk $chunk) : World{
		$hash = World::chunkHash(1, 0);
		$world = $this->createWorld([World::chunkHash(0, 0) => new Chunk([], true), $hash => $chunk]);
		(new \ReflectionProperty(World::class, "autoSaveBudgetNs"))->setValue($world, 1);
		(new \ReflectionMethod(World::class, "internalSaveChunks"))->invoke($world, false);
		self::assertSame([$hash => $chunk], (new \ReflectionProperty(World::class, "deferredAutoSave"))->getValue($world));
		self::assertTrue($this->provider->flushAsyncWrites());
		(new \ReflectionMethod(World::class, "confirmAutoSave"))->invoke($world);
		return $world;
	}

	public function testDeferredAutoSaveSkipsReplacedChunk() : void{
		$original = new Chunk([], true);
		$original->setBlockStateId(1, 2, 3, VanillaBlocks::STONE()->getStateId());
		$world = $this->deferChunk($original);

		$replacement = new Chunk([], true);
		$dirt = VanillaBlocks::DIRT()->getStateId();
		$replacement->setBlockStateId(1, 2, 3, $dirt);
		(new \ReflectionProperty(World::class, "chunks"))->setValue($world, [World::chunkHash(1, 0) => $replacement]);

		(new \ReflectionMethod(World::class, "internalSaveChunks"))->invoke($world, false, true);
		self::assertTrue($this->provider->flushAsyncWrites());
		self::assertTrue($this->provider->loadChunk(1, 0) === null, "Replayed the old chunk after it was replaced");
		self::assertTrue($replacement->isTerrainDirty());
		$world->saveChunks();
		self::assertSame($dirt, $this->provider->loadChunk(1, 0)?->getData()->getSubChunks()[0]->getBlockStateId(1, 2, 3));
	}

	public function testDeferredAutoSaveLeavesNewTileForNextSave() : void{
		$chunk = new Chunk([], true);
		$world = $this->deferChunk($chunk);
		$chunk->addTile(new Chest($world, new Vector3(16, 2, 3)));

		(new \ReflectionMethod(World::class, "internalSaveChunks"))->invoke($world, false, true);
		self::assertTrue($this->provider->flushAsyncWrites());
		self::assertTrue($this->provider->loadChunk(1, 0) === null, "Saved the new tile during the deferred terrain pass");
		self::assertTrue($chunk->isTerrainDirty());
		self::assertSame([], (new \ReflectionProperty(World::class, "deferredAutoSave"))->getValue($world));

		$world->saveChunks();
		self::assertCount(1, $this->provider->loadChunk(1, 0)?->getData()->getTileNBT() ?? []);
	}

	public function testAutoSaveInBackground() : void{
		$chunks = [];
		for($x = 0; $x < 40; ++$x){
			$chunks[World::chunkHash($x, 0)] = new Chunk([], true);
		}
		$world = $this->createWorld($chunks);
		$save = new \ReflectionMethod(World::class, "internalSaveChunks");
		$confirm = new \ReflectionMethod(World::class, "confirmAutoSave");
		$unconfirmed = new \ReflectionProperty(World::class, "unconfirmedChunks");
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

	public function testWaterLayerSurvivesPartialSaveAndWorkerTransfer() : void{
		$chunk = new Chunk([], true);
		$stairs = VanillaBlocks::OAK_STAIRS()->getStateId();
		$water = VanillaBlocks::WATER()->setDecay(3)->getStateId();
		$chunk->setBlockStateId(4, -1, 15, $stairs);
		$this->save($chunk);
		$chunk->setExtraBlockStateId(4, -1, 15, $water);
		self::assertSame([-1], array_keys($chunk->getUnsavedSubChunks()));
		$this->save($chunk);
		$loaded = $this->load();
		$copy = FastChunkSerializer::deserializeTerrain(FastChunkSerializer::serializeTerrain($loaded));
		foreach([$loaded, $copy] as $result){
			self::assertSame($stairs, $result->getBlockStateId(4, -1, 15));
			self::assertSame($water, $result->getExtraBlockStateId(4, -1, 15));
		}
		$loaded->setExtraBlockStateId(4, -1, 15, VanillaBlocks::AIR()->getStateId());
		$this->save($loaded);
		self::assertCount(1, $this->load()->getSubChunk(-1)->getBlockLayersReadOnly());
	}

	public function testLegacyAquaticPlantsRegainTheirSources() : void{
		$chunk = new Chunk([], true);
		$chunk->setBlockStateId(0, 0, 0, VanillaBlocks::KELP()->getStateId());
		$chunk->setBlockStateId(1, 0, 0, VanillaBlocks::SEAGRASS()->getStateId());
		$this->save($chunk);
		$loaded = $this->load();
		$water = VanillaBlocks::WATER()->setStill()->getStateId();
		self::assertSame($water, $loaded->getExtraBlockStateId(0, 0, 0));
		self::assertSame($water, $loaded->getExtraBlockStateId(1, 0, 0));
		self::assertSame(VanillaBlocks::AIR()->getStateId(), $loaded->getExtraBlockStateId(2, 0, 0));
	}

	public function testLegacyAquaticPlantsRegainTheirSourcesInAnExistingWaterLayer() : void{
		$source = VanillaBlocks::WATER()->getStateId();
		$current = VanillaBlocks::WATER()->setDecay(3)->getStateId();
		$chunk = new Chunk([], true);
		$chunk->setBlockStateId(0, 0, 0, VanillaBlocks::KELP()->getStateId());
		$chunk->setBlockStateId(1, 0, 0, VanillaBlocks::SEAGRASS()->getStateId());
		$chunk->setBlockStateId(2, 0, 0, VanillaBlocks::END_ROD()->getStateId());
		$chunk->setExtraBlockStateId(1, 0, 0, $source);
		$chunk->setExtraBlockStateId(2, 0, 0, $current);
		$this->save($chunk);

		$loaded = $this->provider->loadChunk(0, 0);
		self::assertNotNull($loaded);
		self::assertTrue($loaded->isUpgraded());
		$section = $loaded->getData()->getSubChunks()[0];
		self::assertSame(VanillaBlocks::WATER()->setStill()->getStateId(), $section->getExtraBlockStateId(0, 0, 0));
		self::assertSame($source, $section->getExtraBlockStateId(1, 0, 0));
		self::assertSame($current, $section->getExtraBlockStateId(2, 0, 0));

		$this->provider->saveChunk(0, 0, $loaded->getData(), Chunk::DIRTY_FLAG_BLOCKS);
		$reloaded = $this->provider->loadChunk(0, 0);
		self::assertNotNull($reloaded);
		self::assertFalse($reloaded->isUpgraded());
	}

	public function testStateCheckFollowsChanges() : void{
		$subChunk = new SubChunk(0, [], new PalettedBlockArray(0));
		self::assertFalse($subChunk->mayContainStates([5 => true], 1));
		$subChunk->setBlockStateId(0, 0, 0, 5);
		self::assertTrue($subChunk->mayContainStates([5 => true], 1));
		self::assertFalse($subChunk->mayContainStates([6 => true], 2));
		self::assertTrue($subChunk->mayContainStates([5 => true], 1));

		// An empty base must stay at index 0 while the extra layer is in use.
		$subChunk = new SubChunk(0, [new PalettedBlockArray(0), new PalettedBlockArray(5)], new PalettedBlockArray(0));
		self::assertFalse($subChunk->mayContainStates([5 => true], 1));
		$subChunk->collectGarbage();
		self::assertFalse($subChunk->mayContainStates([5 => true], 1));
		self::assertSame(0, $subChunk->getBlockStateId(0, 0, 0));
		self::assertSame(5, $subChunk->getExtraBlockStateId(0, 0, 0));
	}
}
