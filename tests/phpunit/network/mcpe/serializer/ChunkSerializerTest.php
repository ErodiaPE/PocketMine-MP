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
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\network\mcpe\ChunkRequestTask;
use pocketmine\network\mcpe\compression\CompressBatchPromise;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\types\ChunkPosition;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use function array_reverse;
use function chr;

final class ChunkSerializerTest extends TestCase{

	private static function makeChunk() : Chunk{
		$chunk = new Chunk([], true);
		$chunk->setSubChunk(-4, new SubChunk(Block::EMPTY_STATE_ID, [
			new PalettedBlockArray(VanillaBlocks::STONE()->getStateId()),
			new PalettedBlockArray(VanillaBlocks::WATER()->getStateId())
		], new PalettedBlockArray(1)));
		$chunk->setBlockStateId(15, 32, 15, VanillaBlocks::GOLD()->getStateId());
		$chunk->setBlockStateId(15, 160, 15, VanillaBlocks::STONE()->getStateId());
		$chunk->setBlockStateId(15, 319, 15, VanillaBlocks::GOLD()->getStateId());
		$chunk->setBiomeId(0, 0, 0, 65535);
		$chunk->setBiomeId(0, 112, 0, 1);
		return $chunk;
	}

	public function testTerrainSnapshotMatchesFullChunkSerialization() : void{
		foreach([new Chunk([], false), self::makeChunk()] as $chunk){
			$snapshot = FastChunkSerializer::serializeTerrain($chunk);
			$restored = FastChunkSerializer::deserializeTerrain($snapshot);
			foreach([false, true] as $hashIds){
				$translator = (new TypeConverter($hashIds))->getBlockTranslator();
				foreach([DimensionIds::OVERWORLD, DimensionIds::NETHER, DimensionIds::THE_END] as $dimension){
					foreach(["", "\x0a\x00\x00"] as $tiles){
						self::assertSame([
							ChunkSerializer::getSubChunkCount($restored, $dimension),
							ChunkSerializer::serializeFullChunk($restored, $dimension, $translator, $tiles)
						], ChunkSerializer::serializeFullChunkFromTerrain($snapshot, $dimension, $translator, $tiles));
					}
				}
			}
		}
	}

	public function testChunkRequestTaskProducesIdenticalBatch() : void{
		$this->assertIdenticalBatch(self::makeChunk());
	}

	public function testDirectAndBulkPalettes() : void{
		$chunk = self::makeChunk();
		foreach([16, 17, 64] as $section => $size){
			$biomes = new PalettedBlockArray(0);
			for($i = 1; $i < $size; ++$i){
				$biomes->set($i & 15, $i >> 4, 0, $i);
			}
			$chunk->setSubChunk($section, new SubChunk(Block::EMPTY_STATE_ID, [], $biomes));
		}
		$this->assertIdenticalBatch($chunk);
	}

	public function testUnorderedAndSparseSubChunks() : void{
		$reversed = new class([], true) extends Chunk{
			public function getSubChunks() : array{
				return array_reverse(parent::getSubChunks(), true);
			}
		};
		$sparse = new class([], true) extends Chunk{
			public function getSubChunks() : array{
				return [0 => $this->getSubChunk(0)];
			}
		};
		foreach([$reversed, $sparse] as $chunk){
			$chunk->setBlockStateId(1, 0, 1, VanillaBlocks::STONE()->getStateId());
			$this->assertIdenticalBatch($chunk);
		}
	}

	private function assertIdenticalBatch(Chunk $chunk) : void{
		$restored = FastChunkSerializer::deserializeTerrain(FastChunkSerializer::serializeTerrain($chunk));
		$translator = TypeConverter::getInstance()->getBlockTranslator();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		foreach([DimensionIds::OVERWORLD, DimensionIds::NETHER, DimensionIds::THE_END] as $dimension){
			$batch = new ByteBufferWriter();
			PacketBatch::encodePackets($batch, [LevelChunkPacket::create(
				new ChunkPosition(-999, 2000),
				$dimension,
				ChunkSerializer::getSubChunkCount($restored, $dimension),
				null,
				false,
				[],
				ChunkSerializer::serializeFullChunk($restored, $dimension, $translator),
				false
			)]);
			$promise = new CompressBatchPromise();
			$task = new ChunkRequestTask(-999, 2000, $dimension, $chunk, $promise, $compressor);
			$task->onRun();
			$task->onCompletion();
			self::assertSame(chr($compressor->getNetworkType()->value) . $compressor->compress($batch->getData()), $promise->getResult());
		}
	}
}
