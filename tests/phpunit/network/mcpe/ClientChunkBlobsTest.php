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

namespace pocketmine\network\mcpe\cache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pocketmine\block\VanillaBlocks;
use pocketmine\network\mcpe\ChunkRequestTask;
use pocketmine\network\mcpe\compression\CompressBatchPromise;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\types\ChunkCacheBlob;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\serializer\ChunkSerializer;
use pocketmine\world\format\Chunk;
use function array_map;
use function range;
use function substr;

final class ClientChunkBlobsTest extends TestCase{

	/** @return string[] */
	private static function payloads(ChunkCacheBlob ...$blobs) : array{
		return array_map(fn(ChunkCacheBlob $blob) => $blob->getPayload(), $blobs);
	}

	public function testHashIsUnsignedXxh64() : void{
		self::assertSame(-1205034819632174695, ClientChunkBlobs::hashBlob("")); //0xef46db3751d8e999
	}

	public function testOnlyAnnouncedBlobsAreGivenOnce() : void{
		$blobs = new ClientChunkBlobs();
		self::assertFalse($blobs->useExpectedResponse());
		self::assertSame("packet", $blobs->add(ClientChunkBlobs::encode("packet", [-5 => "first", 6 => "", 7 => "third"])));
		self::assertTrue($blobs->useExpectedResponse());
		self::assertFalse($blobs->useExpectedResponse());

		self::assertSame(["third", "first"], self::payloads(...$blobs->resolve([6], [7, 1234, -5])));
		self::assertSame([], $blobs->resolve([], [6, 7, -5]));
	}

	public function testPendingBlobsAreLimited() : void{
		$blobs = new ClientChunkBlobs();
		$hashes = range(1, ClientChunkBlobs::MAX_PENDING);
		$all = [];
		foreach($hashes as $hash){
			$all[$hash] = "x";
		}
		$blobs->add(ClientChunkBlobs::encode("", $all));
		self::assertTrue($blobs->isFull());
		$blobs->resolve([1], []);
		self::assertFalse($blobs->isFull());
	}

	/** @return \Generator<string, array{DimensionIds::*, int}> */
	public static function dimensions() : \Generator{
		yield "overworld" => [DimensionIds::OVERWORLD, 9];
		yield "nether" => [DimensionIds::NETHER, 5];
		yield "end" => [DimensionIds::THE_END, 5];
	}

	/** @phpstan-param DimensionIds::* $dimension */
	#[DataProvider('dimensions')]
	public function testClientCanRebuildTheFullChunk(int $dimension, int $subChunks) : void{
		$chunk = new Chunk([], true);
		$chunk->setBlockStateId(1, 0, 1, VanillaBlocks::STONE()->getStateId());
		$chunk->setBlockStateId(1, 64, 1, VanillaBlocks::DIRT()->getStateId()); //leaves identical empty subchunks in between
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$promise = new CompressBatchPromise();
		$task = new ChunkRequestTask(3, -4, $dimension, $chunk, $promise, $compressor, true);
		$task->onRun();
		$task->onCompletion();

		$blobs = new ClientChunkBlobs();
		$packet = new LevelChunkPacket();
		foreach(PacketBatch::decodeRaw(new ByteBufferReader($compressor->decompress(substr($blobs->add($promise->getResult()), 1)))) as $buffer){
			$packet->decode(new ByteBufferReader($buffer));
		}
		self::assertTrue($packet->isCacheEnabled());
		self::assertSame($dimension, $packet->getDimensionId());
		self::assertSame($subChunks, $packet->getSubChunkCount());
		self::assertCount($subChunks + 1, $packet->getUsedBlobHashes());

		$received = [];
		foreach($blobs->resolve([], $packet->getUsedBlobHashes()) as $blob){
			self::assertSame($blob->getHash(), ClientChunkBlobs::hashBlob($blob->getPayload()));
			$received[$blob->getHash()] = $blob->getPayload();
		}
		self::assertCount(4, $received);
		$payload = "";
		foreach($packet->getUsedBlobHashes() as $hash){
			$payload .= $received[$hash];
		}
		self::assertSame(
			ChunkSerializer::serializeFullChunk($chunk, $dimension, TypeConverter::getInstance()->getBlockTranslator()),
			$payload . $packet->getExtraPayload()
		);
	}
}
