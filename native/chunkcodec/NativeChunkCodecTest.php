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

namespace pocketmine\network\mcpe\serializer;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\LegacyBiomeIdToStringIdMap;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use function erodia_chunk_blobs_v1;
use function implode;
use function strlen;
use function substr;

final class NativeChunkCodecTest extends TestCase{
	public function testEveryPaletteWidthAndDimension() : void{
		$stone = VanillaBlocks::STONE()->getStateId();
		$gold = VanillaBlocks::GOLD()->getStateId();
		$chunk = new Chunk([], true);
		$biomes = LegacyBiomeIdToStringIdMap::getInstance()->getLegacyToStringMap();
		foreach([1, 2, 4, 8, 16, 32, 64, 256, 257] as $i => $size){
			$palette = new PalettedBlockArray(0);
			for($j = 1; $j < $size; ++$j){
				$palette->set($j & 15, ($j >> 4) & 15, $j >> 8, $j);
			}
			$blocks = new PalettedBlockArray($stone);
			$blocks->set(1, 2, 3, $gold);
			$chunk->setSubChunk($i * 2 - 4, new SubChunk(Block::EMPTY_STATE_ID, [$blocks, new PalettedBlockArray($stone)], $palette));
		}
		$terrain = FastChunkSerializer::serializeTerrain($chunk);
		self::assertNull(erodia_chunk_blobs_v1($terrain, -4, 19, [], $biomes));
		foreach([true, false] as $hashed){
			$translator = (new TypeConverter($hashed))->getBlockTranslator();
			foreach([DimensionIds::OVERWORLD, DimensionIds::NETHER, DimensionIds::THE_END] as $dimension){
				[$min, $max] = ChunkSerializer::getDimensionChunkBounds($dimension);
				$expected = ChunkSerializer::serializeFullChunk($chunk, $dimension, $translator, "");
				$blobs = erodia_chunk_blobs_v1($terrain, $min, $max, $translator->getCachedNetworkIds(), $biomes);
				self::assertNotNull($blobs);
				self::assertCount(ChunkSerializer::getSubChunkCount($chunk, $dimension) + 1, $blobs);
				self::assertSame($expected, implode("", $blobs) . "\x00");
				self::assertSame($blobs, ChunkSerializer::serializeBlobsFromTerrain($terrain, $dimension, $translator));
			}
		}
	}

	public function testFallbackAndBounds() : void{
		$chunk = new Chunk([], false);
		$chunk->setBlockStateId(1, 319, 1, VanillaBlocks::STONE()->getStateId());
		$terrain = FastChunkSerializer::serializeTerrain($chunk);
		$translator = TypeConverter::getInstance()->getBlockTranslator();
		ChunkSerializer::serializeFullChunk($chunk, DimensionIds::OVERWORLD, $translator, "");
		$ids = $translator->getCachedNetworkIds();
		self::assertNotNull(erodia_chunk_blobs_v1($terrain, -4, 19, $ids, []));
		for($i = 0; $i < strlen($terrain); ++$i){
			self::assertNull(erodia_chunk_blobs_v1(substr($terrain, 0, $i), -4, 19, $ids, []));
		}
		foreach([[-5, 19], [0, 20], [3, 2]] as [$min, $max]){
			self::assertNull(erodia_chunk_blobs_v1($terrain, $min, $max, $ids, []));
		}
		foreach([1, 2, 8, 9, 12] as $offset){
			$bad = $terrain;
			$bad[$offset] = "\xff";
			self::assertNull(erodia_chunk_blobs_v1($bad, -4, 19, $ids, []));
		}
	}
}
