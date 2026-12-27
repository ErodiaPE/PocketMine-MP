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

/**
 * All Block classes are in here
 */
namespace pocketmine\block\tile;

use pocketmine\nbt\tag\CompoundTag;

final class CopperGolemStatue extends Spawnable{
	private const TAG_POSE = "Pose";
	private const TAG_ACTOR = "Actor";

	private int $pose = 0;
	private ?CompoundTag $actor = null;

	public function getPose() : int{ return $this->pose; }

	public function setPose(int $pose) : void{
		if($pose < 0 || $pose > 3){
			throw new \InvalidArgumentException("Pose must be in range 0-3");
		}
		$this->pose = $pose;
		$this->clearSpawnCompoundCache();
	}

	public function readSaveData(CompoundTag $nbt) : void{
		$pose = $nbt->getInt(self::TAG_POSE, 0);
		$this->setPose($pose >= 0 && $pose <= 3 ? $pose : 0);
		$this->actor = $nbt->getCompoundTag(self::TAG_ACTOR);
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		$nbt->setInt(self::TAG_POSE, $this->pose);
		if($this->actor !== null){
			$nbt->setTag(self::TAG_ACTOR, clone $this->actor);
		}
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$nbt->setInt(self::TAG_POSE, $this->pose);
	}
}
