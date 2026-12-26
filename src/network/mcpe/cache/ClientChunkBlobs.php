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

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\LE;
use pocketmine\network\mcpe\protocol\types\ChunkCacheBlob;
use function count;
use function hash;
use function strlen;
use function substr;
use function unpack;

/**
 * Tracks the chunk blobs which a client may still ask for. The server announces the hashes of the blobs of a chunk, then
 * the client tells which ones it already has, and which ones the server has to send.
 */
final class ClientChunkBlobs{
	/** Chunks are sent in full if the client doesn't tell what it did with the previous ones. */
	public const MAX_PENDING = 4096;

	/**
	 * The blobs are kept as references to the encoded chunk (shared between sessions) to avoid copying them.
	 * @var array{string, int, int}[] hash => [encoded chunk, offset, length]
	 * @phpstan-var array<int, array{string, int, int}>
	 */
	private array $pending = [];

	/** Number of blob status packets the client can send without being rate-limited. */
	private int $expectedResponses = 0;

	/** Returns the hash expected by the client. It's really unsigned, but PHP doesn't have unsigned integers. */
	public static function hashBlob(string $blob) : int{
		/** @phpstan-var array{1: int} $result */
		$result = unpack("J", hash("xxh64", $blob, true));
		return $result[1];
	}

	/**
	 * Packs a compressed chunk packet and its blobs in a single string, which can be given by a worker thread and cached.
	 *
	 * @param string[] $blobs hash => blob
	 * @phpstan-param array<int, string> $blobs
	 */
	public static function encode(string $packet, array $blobs) : string{
		$out = new ByteBufferWriter();
		LE::writeUnsignedInt($out, strlen($packet));
		LE::writeUnsignedInt($out, count($blobs));
		foreach($blobs as $hash => $blob){
			LE::writeSignedLong($out, $hash);
			LE::writeUnsignedInt($out, strlen($blob));
		}
		$out->writeByteArray($packet);
		foreach($blobs as $blob){
			$out->writeByteArray($blob);
		}
		return $out->getData();
	}

	public function isFull() : bool{
		return count($this->pending) >= self::MAX_PENDING;
	}

	/**
	 * Remembers the blobs of a chunk which is about to be sent.
	 *
	 * @return string compressed chunk packet
	 */
	public function add(string $encodedChunk) : string{
		$in = new ByteBufferReader($encodedChunk);
		$packetLength = LE::readUnsignedInt($in);
		$lengths = [];
		for($i = LE::readUnsignedInt($in); $i > 0; --$i){
			$hash = LE::readSignedLong($in);
			$lengths[$hash] = LE::readUnsignedInt($in);
		}
		$packet = $in->readByteArray($packetLength);
		$offset = $in->getOffset();
		foreach($lengths as $hash => $length){
			$this->pending[$hash] = [$encodedChunk, $offset, $length];
			$offset += $length;
		}
		++$this->expectedResponses;
		return $packet;
	}

	public function useExpectedResponse() : bool{
		if($this->expectedResponses > 0){
			--$this->expectedResponses;
			return true;
		}
		return false;
	}

	/**
	 * Only blobs which have been announced to this client can be returned. A hash may be missing if several chunks use
	 * the same blob, in which case the client already received it.
	 *
	 * @param int[] $hitHashes
	 * @param int[] $missHashes
	 *
	 * @return ChunkCacheBlob[] blobs to send
	 * @phpstan-return list<ChunkCacheBlob>
	 */
	public function resolve(array $hitHashes, array $missHashes) : array{
		foreach($hitHashes as $hash){
			unset($this->pending[$hash]);
		}
		$blobs = [];
		foreach($missHashes as $hash){
			if(isset($this->pending[$hash])){
				[$encodedChunk, $offset, $length] = $this->pending[$hash];
				$blobs[] = new ChunkCacheBlob($hash, substr($encodedChunk, $offset, $length));
				unset($this->pending[$hash]);
			}
		}
		return $blobs;
	}
}
