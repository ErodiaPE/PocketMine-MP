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

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;

class Lodestone extends Spawnable{
	use PreservedTagsTrait{
		readSaveData as private readPreservedSaveData;
	}

	private const TAG_TRACKING_HANDLE = "trackingHandle";
	private const PRESERVED_TAGS = [self::TAG_TRACKING_HANDLE];

	// Handles belong to a position. Placing an item must never restore a previous binding.
	public function getCleanedNBT() : ?CompoundTag{ return null; }

	public function copyDataFromItem(\pocketmine\item\Item $item) : void{}

	public function readSaveData(CompoundTag $nbt) : void{
		$this->readPreservedSaveData($nbt);
		$this->clearSpawnCompoundCache();
	}

	public function getTrackingHandle() : int{
		$tag = $this->preserved?->getTag(self::TAG_TRACKING_HANDLE);
		return $tag instanceof IntTag ? $tag->getValue() : 0;
	}

	public function setTrackingHandle(int $handle) : void{
		$this->preserved ??= new CompoundTag();
		$this->preserved->setInt(self::TAG_TRACKING_HANDLE, $handle);
		$this->clearSpawnCompoundCache();
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$nbt->setInt(self::TAG_TRACKING_HANDLE, $this->getTrackingHandle());
	}
}
