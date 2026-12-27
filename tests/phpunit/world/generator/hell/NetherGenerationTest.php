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

namespace pocketmine\world\generator\hell;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\LightArray;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\SimpleChunkManager;
use pocketmine\world\World;

final class NetherGenerationTest extends TestCase{

	public function testOnlyActiveSectionsReceiveNetherBiomes() : void{
		$world = new SimpleChunkManager(0, 128);
		$chunk = new Chunk([], false);
		$world->setChunk(0, 0, $chunk);
		(new Nether(0, ""))->generateChunk($world, 0, 0);

		self::assertSame(BiomeIds::OCEAN, $chunk->getBiomeId(0, -1, 0));
		self::assertSame(BiomeIds::HELL, $chunk->getBiomeId(0, 0, 0));
		self::assertSame(BiomeIds::HELL, $chunk->getBiomeId(0, 127, 0));
		self::assertSame(BiomeIds::OCEAN, $chunk->getBiomeId(0, 128, 0));
	}

	public function testDefaultGenerationMatchesLegacySerializedTerrain() : void{
		$world = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		foreach([0, 812873, -18449, 2147483647] as $seed){
			$generator = new Nether($seed, "");
			$legacy = new class($seed, "") extends Nether{};
			foreach([[0, 0], [-1, -1], [16, -17], [12345, -6789]] as [$x, $z]){
				$actual = new Chunk([], false);
				$expected = new Chunk([], false);
				$sections = $actual->getSubChunks();
				$skyLight = LightArray::fill(12);
				$blockLight = LightArray::fill(3);
				$sections[-4]->setBlockSkyLightArray($skyLight);
				$sections[-4]->setBlockLightArray($blockLight);
				$actual->clearTerrainDirtyFlags();
				$expected->clearTerrainDirtyFlags();
				$world->setChunk($x, $z, $actual);
				$generator->generateChunk($world, $x, $z);
				$world->setChunk($x, $z, $expected);
				$legacy->generateChunk($world, $x, $z);

				self::assertSame($sections, $actual->getSubChunks());
				self::assertSame($skyLight, $sections[-4]->getBlockSkyLightArray());
				self::assertSame($blockLight, $sections[-4]->getBlockLightArray());
				self::assertSame($expected->getBlockRevisions(), $actual->getBlockRevisions());
				self::assertSame($expected->getTerrainDirtyFlags(), $actual->getTerrainDirtyFlags());
				self::assertTrue(
					FastChunkSerializer::serializeTerrain($expected) === FastChunkSerializer::serializeTerrain($actual),
					"Serialized Nether terrain differs for seed $seed at $x, $z"
				);

				// Changes to a single section must not alter other sections or the cached template.
				$actual->setBiomeId(0, World::Y_MIN, 0, BiomeIds::OCEAN);
				self::assertSame(BiomeIds::HELL, $actual->getBiomeId(0, World::Y_MIN + 16, 0));
			}
		}
	}

	public function testExistingSectionsAndPaletteReferencesArePreserved() : void{
		$world = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		$supplied = new PalettedBlockArray(BiomeIds::PLAINS);
		$section = new SubChunk(Block::EMPTY_STATE_ID, [], $supplied);
		$chunk = new Chunk([-4 => $section], false);
		$exposed = $chunk->getSubChunk(-3)->getBiomeArray();
		$outsideGeneratedHeight = VanillaBlocks::STONE()->getStateId();
		$chunk->setBlockStateId(1, World::Y_MIN, 2, $outsideGeneratedHeight);
		$world->setChunk(0, 0, $chunk);
		(new Nether(0, ""))->generateChunk($world, 0, 0);

		self::assertSame($section, $chunk->getSubChunk(-4));
		self::assertSame($supplied, $section->getBiomeArray());
		self::assertSame($exposed, $chunk->getSubChunk(-3)->getBiomeArray());
		self::assertSame(BiomeIds::HELL, $supplied->get(15, 15, 15));
		self::assertSame(BiomeIds::HELL, $exposed->get(15, 15, 15));
		self::assertSame($outsideGeneratedHeight, $chunk->getBlockStateId(1, World::Y_MIN, 2));
	}

	public function testChunkSubclassReceivesBiomeWrites() : void{
		$world = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		$chunk = new class([], false) extends Chunk{
			public int $biomeWrites = 0;

			public function setBiomeId(int $x, int $y, int $z, int $biomeId) : void{
				++$this->biomeWrites;
				parent::setBiomeId($x, $y, $z, $biomeId);
			}
		};
		$world->setChunk(0, 0, $chunk);
		(new Nether(0, ""))->generateChunk($world, 0, 0);

		self::assertSame((World::Y_MAX - World::Y_MIN) * Chunk::EDGE_LENGTH ** 2, $chunk->biomeWrites);
		self::assertSame(BiomeIds::HELL, $chunk->getBiomeId(0, World::Y_MIN, 0));
	}
}
