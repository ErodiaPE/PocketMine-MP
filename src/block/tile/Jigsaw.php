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

use pocketmine\nbt\tag\StringTag;
use function mb_check_encoding;
use function strlen;

class Jigsaw extends PreservedDataTile{
	private const TAG_NAME = "name";
	private const TAG_TARGET = "target";
	private const TAG_TARGET_POOL = "target_pool";
	private const TAG_FINAL_STATE = "final_state";
	private const TAG_JOINT = "joint";

	public function getName() : string{
		return $this->getStoredString(self::TAG_NAME) ?? "minecraft:empty";
	}

	public function getTarget() : string{
		return $this->getStoredString(self::TAG_TARGET) ?? "minecraft:empty";
	}

	public function getTargetPool() : string{
		return $this->getStoredString(self::TAG_TARGET_POOL) ?? "minecraft:empty";
	}

	public function getFinalState() : string{
		return $this->getStoredString(self::TAG_FINAL_STATE) ?? "minecraft:air";
	}

	/** Null means the attachment rule is unspecified and should follow the block orientation. */
	public function isRollable() : ?bool{
		return match($this->getStoredString(self::TAG_JOINT)){
			"rollable" => true,
			"aligned" => false,
			default => null
		};
	}

	public function setAttachment(string $name, string $target, string $pool, string $finalState, bool $rollable) : void{
		$fields = [
			self::TAG_NAME => $name,
			self::TAG_TARGET => $target,
			self::TAG_TARGET_POOL => $pool,
			self::TAG_FINAL_STATE => $finalState
		];
		foreach($fields as $value){
			if($value === "" || strlen($value) > 32767 || !mb_check_encoding($value, "UTF-8")){
				throw new \InvalidArgumentException("Jigsaw attachment fields must be nonempty UTF-8 strings of at most 32767 bytes");
			}
		}
		foreach($fields as $tag => $value){
			$this->setStoredTag($tag, new StringTag($value));
		}
		$this->setStoredTag(self::TAG_JOINT, new StringTag($rollable ? "rollable" : "aligned"));
	}
}
