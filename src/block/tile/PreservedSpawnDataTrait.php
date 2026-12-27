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

use pocketmine\item\Item;
use pocketmine\nbt\tag\CompoundTag;

/**
 * Shares the moving block and piston animation tags with the client separately from the saved data.
 */
trait PreservedSpawnDataTrait{
	use PreservedTagsTrait{
		readSaveData as private readPreservedSaveData;
	}

	public function readSaveData(CompoundTag $nbt) : void{
		$this->readPreservedSaveData($nbt);
		$this->clearSpawnCompoundCache();
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		if($this->preserved !== null){
			$this->writeKnownTags($this->preserved, $nbt);
		}
		// The transported block entity may contain inventories or operator data.
		$nbt->removeTag("movingEntity");
	}

	public function getCleanedNBT() : ?CompoundTag{
		return null;
	}

	/** This is internal movement state, items must not be able to forge it. */
	public function copyDataFromItem(Item $item) : void{
		//The moving block and piston animation must come from the world.
	}
}
