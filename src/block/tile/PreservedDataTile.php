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

use pocketmine\data\SavedDataLoadingException;
use pocketmine\item\Item;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\tag\Tag;
use pocketmine\VersionInfo;

/**
 * Retains imported Bedrock data, including fields a block entity does not yet interpret.
 * Subclasses expose supported fields through typed methods and choose which fields clients receive.
 */
abstract class PreservedDataTile extends Spawnable{
	private ?CompoundTag $data = null;

	public function readSaveData(CompoundTag $nbt) : void{
		$data = clone $nbt;
		$data->removeTag(self::TAG_ID, self::TAG_X, self::TAG_Y, self::TAG_Z, VersionInfo::TAG_WORLD_DATA_VERSION);
		$this->data = $data;
		$this->clearSpawnCompoundCache();
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		if($this->data !== null){
			foreach($this->data as $name => $tag){
				$nbt->setTag($name, clone $tag);
			}
		}
	}

	protected function getStoredTag(string $name) : ?Tag{
		$tag = $this->data?->getTag($name);
		return $tag !== null ? clone $tag : null;
	}

	protected function setStoredTag(string $name, ?Tag $tag) : void{
		if($tag !== null){
			($this->data ??= new CompoundTag())->setTag($name, clone $tag);
		}else{
			$this->data?->removeTag($name);
		}
		$this->clearSpawnCompoundCache();
	}

	protected function getStoredCompound(string $name) : ?CompoundTag{
		$tag = $this->getStoredTag($name);
		return $tag instanceof CompoundTag ? $tag : null;
	}

	protected static function readIntegerTag(?Tag $tag) : ?int{
		return $tag instanceof ByteTag || $tag instanceof ShortTag || $tag instanceof IntTag || $tag instanceof LongTag ? $tag->getValue() : null;
	}

	protected function getStoredInteger(string $name) : ?int{
		return self::readIntegerTag($this->data?->getTag($name));
	}

	protected static function readStringTag(?Tag $tag) : ?string{
		return $tag instanceof StringTag ? $tag->getValue() : null;
	}

	protected function getStoredString(string $name) : ?string{
		return self::readStringTag($this->data?->getTag($name));
	}

	protected static function readItemTag(?Tag $tag) : ?Item{
		if(!$tag instanceof CompoundTag){
			return null;
		}
		try{
			return Item::nbtDeserialize($tag);
		}catch(SavedDataLoadingException){
			return null;
		}
	}

	/** @return list<Item>|null Null if any item is unreadable. */
	protected static function readItemList(?Tag $tag) : ?array{
		if($tag === null){
			return [];
		}
		if(!$tag instanceof ListTag || ($tag = $tag->cast(CompoundTag::class)) === null){
			return null;
		}
		$items = [];
		foreach($tag as $itemTag){
			$item = self::readItemTag($itemTag);
			if($item === null || $item->isNull() || $item->getCount() > $item->getMaxStackSize()){
				return null;
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * @param list<Item> $items
	 * @return ListTag<CompoundTag>
	 */
	protected static function writeItemList(array $items) : ListTag{
		$tags = [];
		foreach($items as $item){
			if($item->isNull() || $item->getCount() > $item->getMaxStackSize()){
				throw new \InvalidArgumentException("Rewards must be nonempty stacks within the item's stack limit");
			}
			$tags[] = $item->nbtSerialize();
		}
		return new ListTag($tags, NBT::TAG_Compound);
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		// Saved data is only sent when a subclass exposes a field required for rendering.
	}

	final public function copyDataFromItem(Item $item) : void{
		// Items may not supply world block entity data.
	}

	final public function getCleanedNBT() : ?CompoundTag{
		return null;
	}
}
