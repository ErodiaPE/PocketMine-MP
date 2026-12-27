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

namespace pocketmine\world\generator\normal;

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\world\biome\BiomeRegistry;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\SimpleChunkManager;
use pocketmine\world\World;
use function array_keys;

final class NormalGenerationTest extends TestCase{

	public function testDefaultTerrainMatchesCustomChunk() : void{
		$world = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		foreach([0, 812873, -18449, 2147483647] as $seed){
			$generator = new Normal($seed, "");
			foreach([[0, 0], [-1, -1], [16, -17], [12345, -6789]] as [$x, $z]){
				$this->assertSameTerrain($world, $generator, $x, $z);
			}
		}
	}

	public function testCustomBiomeElevationsMatchPhpFallback() : void{
		$registry = BiomeRegistry::getInstance();
		$saved = [];
		try{
			foreach([
				BiomeIds::OCEAN, BiomeIds::RIVER, BiomeIds::SWAMPLAND, BiomeIds::ICE_PLAINS,
				BiomeIds::PLAINS, BiomeIds::DESERT, BiomeIds::TAIGA, BiomeIds::FOREST,
				BiomeIds::BIRCH_FOREST, BiomeIds::EXTREME_HILLS, BiomeIds::EXTREME_HILLS_EDGE
			] as $id){
				$biome = $registry->getBiome($id);
				$saved[] = [$biome, $biome->getMinElevation(), $biome->getMaxElevation()];
				$biome->setElevation(64, 62);
			}
			$this->assertSameTerrain(new SimpleChunkManager(World::Y_MIN, World::Y_MAX), new Normal(812873, ""), -1, 0);
		}finally{
			foreach($saved as [$biome, $min, $max]){
				$biome->setElevation($min, $max);
			}
		}
	}

	private function assertSameTerrain(SimpleChunkManager $world, Normal $generator, int $x, int $z) : void{
		$actual = new Chunk([], false);
		$expected = new class([], false) extends Chunk{
			public bool $receivedBlockWrite = false;

			public function setBlockStateId(int $x, int $y, int $z, int $block) : void{
				$this->receivedBlockWrite = true;
				parent::setBlockStateId($x, $y, $z, $block);
			}
		};

		foreach([$expected, $actual] as $chunk){
			$chunk->setSavedBlockRevisions($chunk->getBlockRevisions());
			$chunk->clearTerrainDirtyFlags();
			self::assertSame([], $chunk->getUnsavedSubChunks());
			$world->setChunk($x, $z, $chunk);
			$generator->generateChunk($world, $x, $z);
			self::assertCount(Chunk::MAX_SUBCHUNKS, $chunk->getUnsavedSubChunks());
			self::assertTrue($chunk->getTerrainDirtyFlag(Chunk::DIRTY_FLAG_BLOCKS));
		}

		self::assertTrue($expected->receivedBlockWrite);
		self::assertSame($expected->getTerrainDirtyFlags(), $actual->getTerrainDirtyFlags());
		self::assertTrue(
			FastChunkSerializer::serializeTerrain($expected) === FastChunkSerializer::serializeTerrain($actual),
			"Serialized terrain differs at chunk $x, $z"
		);
		foreach([$expected, $actual] as $chunk){
			$chunk->setSavedBlockRevisions($chunk->getBlockRevisions());
			$chunk->clearTerrainDirtyFlags();
			self::assertSame([], $chunk->getUnsavedSubChunks());
			$chunk->setBlockStateId(1, World::Y_MAX - 1, 1, VanillaBlocks::STONE()->getStateId());
			self::assertSame([Chunk::MAX_SUBCHUNK_INDEX], array_keys($chunk->getUnsavedSubChunks()));
			self::assertTrue($chunk->getTerrainDirtyFlag(Chunk::DIRTY_FLAG_BLOCKS));
		}
		$world->cleanChunks();
	}
}
