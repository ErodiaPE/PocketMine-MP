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

use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\Packet;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use function count;
use function implode;
use function strlen;

/** @internal */
final class PacketBatchEncoder{
	private function __construct(){
		//NOOP
	}

	private static function frame(string $buffer) : string{
		//A single length prefix and payload can be joined without an intermediate batch writer.
		return VarInt::packUnsignedInt(strlen($buffer)) . $buffer;
	}

	public static function encodeSingle(Packet $packet) : string{
		$writer = new ByteBufferWriter();
		$packet->encode($writer);
		return self::frame($writer->getData());
	}

	/** @param list<string> $buffers */
	public static function encodeRaw(array $buffers) : string{
		if(count($buffers) === 1){
			return self::frame($buffers[0]);
		}
		//Bound temporary references for plugin-generated batches with many tiny packets.
		if(count($buffers) <= 64){
			$parts = [];
			foreach($buffers as $buffer){
				$parts[] = VarInt::packUnsignedInt(strlen($buffer));
				$parts[] = $buffer;
			}
			return implode("", $parts);
		}
		$writer = new ByteBufferWriter();
		PacketBatch::encodeRaw($writer, $buffers);
		return $writer->getData();
	}
}
