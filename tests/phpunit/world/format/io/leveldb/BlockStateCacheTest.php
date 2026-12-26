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
use pocketmine\data\bedrock\block\BlockStateData;
use pocketmine\data\bedrock\block\BlockStateSerializer;
use pocketmine\data\bedrock\WorldDataVersions;
use pocketmine\nbt\LittleEndianNbtSerializer;
use pocketmine\nbt\TreeRoot;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use pocketmine\world\WorldCreationOptions;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function chr;
use function is_dir;
use function random_bytes;
use function str_repeat;
use function substr;
use function sys_get_temp_dir;

final class BlockStateCacheTest extends TestCase{
	private string $path;
	private LevelDB $provider;

	protected function setUp() : void{
		$this->path = Path::join(sys_get_temp_dir(), "pmmp-leveldb-" . bin2hex(random_bytes(8)));
		LevelDB::generate($this->path, "test", WorldCreationOptions::create());
		$this->provider = new LevelDB($this->path, new \SimpleLogger());
	}

	protected function tearDown() : void{
		if(isset($this->provider)){
			$this->provider->close();
		}
		if(isset($this->path) && is_dir($this->path)){
			Filesystem::recursiveUnlink($this->path);
		}
	}

	private function saveStone() : void{
		$chunk = new Chunk([], true);
		$chunk->setBlockStateId(0, 0, 0, VanillaBlocks::STONE()->getStateId());
		$this->provider->saveChunk(0, 0, new ChunkData($chunk->getSubChunks(), true, [], []), Chunk::DIRTY_FLAGS_ALL);
	}

	private function readBlock() : int{
		$chunk = $this->provider->loadChunk(0, 0);
		self::assertNotNull($chunk);
		return $chunk->getData()->getSubChunks()[0]->getBlockStateId(0, 0, 0);
	}

	public function testWarmCacheRespectsNewBlockMappings() : void{
		$this->saveStone();
		$stone = VanillaBlocks::STONE()->getStateId();
		self::assertSame($stone, $this->readBlock());
		$name = GlobalBlockStateHandlers::getSerializer()->serialize($stone)->getName();
		$decoder = GlobalBlockStateHandlers::getDeserializer();
		$original = $decoder->getDeserializerForId($name);
		self::assertNotNull($original);
		try{
			$decoder->map($name, static fn() => VanillaBlocks::DIRT());
			self::assertSame(VanillaBlocks::DIRT()->getStateId(), $this->readBlock());
		}finally{
			$decoder->map($name, $original);
		}
		self::assertSame($stone, $this->readBlock());
	}

	public function testMatchingPrefixesAndTruncatedRoots() : void{
		$this->saveStone();
		$key = LevelDB::chunkIndex(0, 0) . ChunkDataKey::SUBCHUNK . "\x00";
		$header = chr(WorldDataVersions::SUBCHUNK) . "\x01\x00";
		$nbt = new LittleEndianNbtSerializer();
		$name = str_repeat("x", 48);
		$encode = static fn(int $id) => $nbt->write(new TreeRoot(GlobalBlockStateHandlers::getSerializer()->serialize($id)->toNbt(), $name));
		$stone = VanillaBlocks::STONE()->getStateId();
		$dirt = VanillaBlocks::DIRT()->getStateId();
		foreach([$stone, $dirt, $stone] as $id){
			$this->provider->getDatabase()->put($key, $header . $encode($id));
			self::assertSame($id, $this->readBlock());
		}

		$this->provider->getDatabase()->put($key, $header . substr($encode($stone), 0, -1));
		$this->expectException(CorruptedChunkException::class);
		$this->expectExceptionMessage("Invalid blockstate NBT at offset 0");
		$this->readBlock();
	}

	public function testCustomProviderControlsSerialization() : void{
		$this->provider->close();
		$this->provider = $provider = new class($this->path, new \SimpleLogger()) extends LevelDB{
			public function useSerializer(BlockStateSerializer $serializer) : void{
				$this->blockStateSerializer = $serializer;
			}
		};
		$this->saveStone();
		self::assertSame(VanillaBlocks::STONE()->getStateId(), $this->readBlock());
		$provider->useSerializer(new class implements BlockStateSerializer{
			public function serialize(int $stateId) : BlockStateData{
				$stone = VanillaBlocks::STONE()->getStateId();
				return GlobalBlockStateHandlers::getSerializer()->serialize($stateId === $stone ? VanillaBlocks::DIRT()->getStateId() : $stateId);
			}
		});
		$this->saveStone();
		self::assertSame(VanillaBlocks::DIRT()->getStateId(), $this->readBlock());
	}
}
