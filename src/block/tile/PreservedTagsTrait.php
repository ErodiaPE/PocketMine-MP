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
use pocketmine\VersionInfo;

/**
 * Retains imported fields on disk. The using class lists fields it can share in its PRESERVED_TAGS constant.
 */
trait PreservedTagsTrait{
	private ?CompoundTag $preserved = null;
	private ?CompoundTag $preservedDefaults = null;

	public function readSaveData(CompoundTag $nbt) : void{
		$this->preservedDefaults ??= $this->preserved !== null ? clone $this->preserved : new CompoundTag();
		$preserved = clone $this->preservedDefaults;
		foreach($nbt as $name => $tag){
			$preserved->setTag($name, clone $tag);
		}
		$preserved->removeTag(self::TAG_ID, self::TAG_X, self::TAG_Y, self::TAG_Z, VersionInfo::TAG_WORLD_DATA_VERSION);
		$this->preserved = $preserved;
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		if($this->preserved === null){
			return;
		}
		foreach($this->preserved as $name => $tag){
			$nbt->setTag($name, clone $tag);
		}
	}

	protected function writeKnownTags(CompoundTag $source, CompoundTag $destination) : void{
		foreach(self::PRESERVED_TAGS as $name){
			$tag = $source->getTag($name);
			if($tag !== null){
				$destination->setTag($name, clone $tag);
			}
		}
	}

	public function getCleanedNBT() : ?CompoundTag{
		if($this->preserved === null){
			return null;
		}
		$this->writeKnownTags($this->preserved, $nbt = new CompoundTag());
		return $nbt->getCount() > 0 ? $nbt : null;
	}

	public function copyDataFromItem(Item $item) : void{
		$customData = $item->getCustomBlockData();
		if($customData !== null){
			$this->writeKnownTags($customData, $nbt = new CompoundTag());
			$this->readSaveData($nbt);
		}
	}
}
