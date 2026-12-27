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

namespace pocketmine\block\tile;

use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\StringTag;
use function mb_check_encoding;
use function strlen;

class CommandBlock extends PreservedDataTile{
	private const TAG_COMMAND = "Command";
	private const TAG_TICK_DELAY = "TickDelay";
	private const TAG_AUTO = "auto";
	private const TAG_TRACK_OUTPUT = "TrackOutput";

	/** Returns the saved command. Reading or modifying the command does not execute it. */
	public function getCommand() : string{
		return $this->getStoredString(self::TAG_COMMAND) ?? "";
	}

	public function setCommand(string $command) : void{
		if(strlen($command) > 32767 || !mb_check_encoding($command, "UTF-8")){
			throw new \InvalidArgumentException("Expected a UTF-8 command of at most 32767 bytes");
		}
		$this->setStoredTag(self::TAG_COMMAND, new StringTag($command));
	}

	public function getTickDelay() : int{
		$delay = $this->getStoredInteger(self::TAG_TICK_DELAY);
		return $delay !== null && $delay >= 0 && $delay <= 0x7fffffff ? $delay : 0;
	}

	public function setTickDelay(int $delay) : void{
		if($delay < 0){
			throw new \InvalidArgumentException("Tick delay must be non-negative");
		}
		$this->setStoredTag(self::TAG_TICK_DELAY, new IntTag($delay));
	}

	public function isAutomatic() : bool{
		return ($this->getStoredInteger(self::TAG_AUTO) ?? 0) !== 0;
	}

	public function setAutomatic(bool $automatic) : void{
		$this->setStoredTag(self::TAG_AUTO, new ByteTag($automatic ? 1 : 0));
	}

	public function tracksOutput() : bool{
		return ($this->getStoredInteger(self::TAG_TRACK_OUTPUT) ?? 1) !== 0;
	}

	public function setTracksOutput(bool $trackOutput) : void{
		$this->setStoredTag(self::TAG_TRACK_OUTPUT, new ByteTag($trackOutput ? 1 : 0));
	}
}
