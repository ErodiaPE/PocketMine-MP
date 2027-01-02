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
use pocketmine\network\mcpe\protocol\ResourcePackChunkDataPacket;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use function array_fill;
use function str_repeat;

final class PacketBatchEncoderTest extends TestCase{
	public function testLengthBoundariesAndOrder() : void{
		$buffers = [];
		foreach([0, 1, 127, 128, 16383, 16384, 262144, 1048576] as $size){
			$buffer = str_repeat("\xff", $size);
			$buffers[] = $buffer;
			$this->checkBatch([$buffer]);
		}
		$this->checkBatch($buffers);
		$this->checkBatch([]);
		$this->checkBatch(array_fill(0, 64, "\x00\x01"));
		$this->checkBatch(array_fill(0, 65, "\x00\x01"));
	}

	/** @param list<string> $buffers */
	private function checkBatch(array $buffers) : void{
		$writer = new ByteBufferWriter();
		PacketBatch::encodeRaw($writer, $buffers);
		self::assertSame($writer->getData(), PacketBatchEncoder::encodeRaw($buffers));
	}

	public function testResourcePackChunk() : void{
		$packet = ResourcePackChunkDataPacket::create("dbe7dbd1-1f54-4b9d-9805-0196eb49f71b", 1, 262144, str_repeat("\x00\xff", 131072));
		$writer = new ByteBufferWriter();
		PacketBatch::encodePackets($writer, [$packet]);
		self::assertSame($writer->getData(), PacketBatchEncoder::encodeSingle($packet));
	}
}
