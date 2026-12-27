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
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\StringTag;
use function mb_check_encoding;
use function mb_scrub;
use function mb_strcut;
use function strlen;

class Chalkboard extends PreservedDataTile{
	private const TAG_TEXT = "Text";
	private const TAG_LOCKED = "Locked";
	private const MAX_TEXT_BYTES = 32767;

	public function getText() : string{
		return mb_strcut(mb_scrub($this->getStoredString(self::TAG_TEXT) ?? "", "UTF-8"), 0, self::MAX_TEXT_BYTES, "UTF-8");
	}

	public function setText(string $text) : void{
		if(strlen($text) > self::MAX_TEXT_BYTES || !mb_check_encoding($text, "UTF-8")){
			throw new \InvalidArgumentException("Chalkboard text must be UTF-8 and at most " . self::MAX_TEXT_BYTES . " bytes");
		}
		$this->setStoredTag(self::TAG_TEXT, new StringTag($text));
	}

	public function isLocked() : bool{
		return ($this->getStoredInteger(self::TAG_LOCKED) ?? 0) !== 0;
	}

	public function setLocked(bool $locked) : void{
		$this->setStoredTag(self::TAG_LOCKED, new ByteTag($locked ? 1 : 0));
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$nbt->setString(self::TAG_TEXT, $this->getText());
		$nbt->setByte(self::TAG_LOCKED, $this->isLocked() ? 1 : 0);
	}
}
