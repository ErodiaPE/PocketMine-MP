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

use pocketmine\data\bedrock\block\BlockTypeNames;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\data\bedrock\item\SavedItemStackData;
use pocketmine\item\Item;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use function array_map;

class DecoratedPot extends Spawnable{
	public const TAG_SHERDS = "sherds"; //TAG_List<TAG_String>, one item ID per face
	private const TAG_ITEM = "item"; //TAG_Compound

	public const PLAIN_SHERD = "minecraft:brick";

	/** @var string[] */
	private array $sherds = [];
	private ?Item $item = null;
	/** Stored item which couldn't be deserialized, kept so that it isn't destroyed on save */
	private ?CompoundTag $unknownItem = null;

	/** @return string[] */
	public function getSherds() : array{ return $this->sherds; }

	public function getItem() : ?Item{
		return $this->item === null ? null : clone $this->item;
	}

	public function setItem(?Item $item) : void{
		$item = $item !== null && !$item->isNull() ? $item : null;
		if($this->unknownItem === null && ($item === null ? $this->item === null : $this->item?->equalsExact($item) === true)){
			return;
		}
		$this->item = $item === null ? null : clone $item;
		$this->unknownItem = null;
		$this->notifyContentsChanged();
	}

	public function canInsert(Item $item) : bool{
		return !$item->isNull() && $this->unknownItem === null &&
			($this->item === null || ($this->item->canStackWith($item) && $this->item->getCount() < $this->item->getMaxStackSize()));
	}

	/**
	 * Puts one item from the given stack into the pot, if possible.
	 */
	public function insertOne(Item $item) : bool{
		if(!$this->canInsert($item)){
			return false;
		}
		if($this->item === null){
			$this->item = $item->pop();
		}else{
			$item->pop();
			$this->item->setCount($this->item->getCount() + 1);
		}
		$this->notifyContentsChanged();
		return true;
	}

	private function notifyContentsChanged() : void{
		if(!$this->closed && $this->position->isValid()){
			$world = $this->position->getWorld();
			if($world->isInLoadedTerrain($this->position)){
				$world->notifyNeighbourBlockUpdate($this->position);
			}
		}
	}

	public function readSaveData(CompoundTag $nbt) : void{
		$sherds = [];
		if(($list = $nbt->getTag(self::TAG_SHERDS)) instanceof ListTag){
			foreach($list as $tag){
				if($tag instanceof StringTag){
					$sherds[] = $tag->getValue();
				}
			}
		}
		$this->sherds = $sherds;

		$this->item = null;
		$this->unknownItem = null;
		if(($itemTag = $nbt->getCompoundTag(self::TAG_ITEM)) !== null && !self::isEmptyItemTag($itemTag)){
			$item = Item::safeNbtDeserialize($itemTag, "DecoratedPot ($this->position) item");
			if($item->isNull()){
				$this->unknownItem = clone $itemTag;
			}else{
				$this->item = $item;
			}
		}
	}

	/** Whether the tag describes no item at all, as opposed to an item we don't know */
	private static function isEmptyItemTag(CompoundTag $tag) : bool{
		$name = $tag->getTag(SavedItemData::TAG_NAME);
		$count = $tag->getTag(SavedItemStackData::TAG_COUNT);
		return $tag->count() === 0 ||
			($name instanceof StringTag && ($name->getValue() === "" || $name->getValue() === BlockTypeNames::AIR)) ||
			($count instanceof ByteTag && $count->getValue() === 0);
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		$this->writeSherds($nbt);
		if($this->item !== null){
			$nbt->setTag(self::TAG_ITEM, $this->item->nbtSerialize());
		}elseif($this->unknownItem !== null){
			$nbt->setTag(self::TAG_ITEM, clone $this->unknownItem);
		}
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$this->writeSherds($nbt);
	}

	private function writeSherds(CompoundTag $nbt) : void{
		if($this->sherds !== []){
			$nbt->setTag(self::TAG_SHERDS, new ListTag(
				array_map(fn(string $sherd) => new StringTag($sherd), $this->sherds),
				NBT::TAG_String
			));
		}
	}

	protected function onBlockDestroyedHook() : void{
		if($this->item !== null){
			$this->position->getWorld()->dropItem($this->position->add(0.5, 0.5, 0.5), $this->item);
			$this->item = null;
		}
	}
}
