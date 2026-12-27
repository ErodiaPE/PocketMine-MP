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

use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;

class EndGateway extends PreservedDataTile{
	private const TAG_AGE = "Age";
	private const TAG_EXIT_PORTAL = "ExitPortal";

	public function getAge() : int{
		$age = $this->getStoredInteger(self::TAG_AGE);
		return $age !== null && $age >= 0 && $age <= 0x7fffffff ? $age : 0;
	}

	public function setAge(int $age) : void{
		if($age < 0){
			throw new \InvalidArgumentException("Gateway age must be non-negative");
		}
		$this->setStoredTag(self::TAG_AGE, new IntTag($age));
	}

	public function getExitPortal() : ?Vector3{
		$tag = $this->getStoredTag(self::TAG_EXIT_PORTAL);
		if(!$tag instanceof ListTag || $tag->count() !== 3 || ($tag = $tag->cast(IntTag::class)) === null){
			return null;
		}
		[$x, $y, $z] = $tag->getValue();
		return new Vector3($x->getValue(), $y->getValue(), $z->getValue());
	}

	public function setExitPortal(?Vector3 $position) : void{
		$this->setStoredTag(self::TAG_EXIT_PORTAL, $position !== null ? new ListTag([
			new IntTag($position->getFloorX()),
			new IntTag($position->getFloorY()),
			new IntTag($position->getFloorZ())
		], NBT::TAG_Int) : null);
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$nbt->setInt(self::TAG_AGE, $this->getAge());
	}
}
