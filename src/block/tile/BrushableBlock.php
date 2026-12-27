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

use pocketmine\block\utils\ArchaeologyLoot;
use pocketmine\data\SavedDataLoadingException;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\nbt\tag\CompoundTag;

/**
 * The hidden item and loot source are persisted separately from the runtime brushing timers.
 */
class BrushableBlock extends PreservedDataTile{
	public const TAG_ITEM = "item";
	private const TAG_LOOT_TABLE = "LootTable";
	private const TAG_LOOT_TABLE_SEED = "LootTableSeed";

	private int $brushCount = 0;
	private int $nextBrushTick = 0;
	private int $resetTick = 0;
	private bool $completingBrush = false;

	public function isCompletingBrush() : bool{ return $this->completingBrush; }
	public function setCompletingBrush(bool $completingBrush) : void{ $this->completingBrush = $completingBrush; }

	public function getBrushCount() : int{ return $this->brushCount; }

	public function setBrushCount(int $brushCount) : void{
		if($brushCount < 0 || $brushCount > 10){
			throw new \InvalidArgumentException("Brush count must be in range 0 ... 10");
		}
		$this->brushCount = $brushCount;
	}

	/** Earliest server tick at which the block can be brushed again. */
	public function getNextBrushTick() : int{ return $this->nextBrushTick; }

	public function setNextBrushTick(int $tick) : void{ $this->nextBrushTick = $tick; }

	/** Server tick from which the progress starts to go back. */
	public function getResetTick() : int{ return $this->resetTick; }

	public function setResetTick(int $tick) : void{ $this->resetTick = $tick; }

	/**
	 * Returns the hidden item, AIR if there is none, or null if there is one which can't be read.
	 */
	public function getHiddenItem() : ?Item{
		$itemTag = $this->getStoredTag(self::TAG_ITEM);
		if($itemTag === null || ($itemTag instanceof CompoundTag && $itemTag->getCount() === 0)){
			return $this->getStoredTag(self::TAG_LOOT_TABLE) === null ? VanillaItems::AIR() : null;
		}
		if(!$itemTag instanceof CompoundTag){
			return null;
		}
		try{
			$item = Item::nbtDeserialize($itemTag);
			return $item->isNull() ? null : $item;
		}catch(SavedDataLoadingException $e){
			\GlobalLogger::get()->error("BrushableBlock ($this->position): Error deserializing hidden item: " . $e->getMessage());
			return null;
		}
	}

	/** Replaces the resolved item. Passing null keeps any saved loot-table reference. */
	public function setHiddenItem(?Item $item) : void{
		if($item !== null && ($item->isNull() || $item->getCount() > $item->getMaxStackSize())){
			throw new \InvalidArgumentException("A hidden item must be a nonempty stack within the item's stack limit");
		}
		$this->setStoredTag(self::TAG_ITEM, $item?->nbtSerialize());
	}

	/** Resolves the vanilla source once and persists the reward before calling block events. */
	public function resolveHiddenItem() : ?Item{
		$itemTag = $this->getStoredTag(self::TAG_ITEM);
		if($itemTag !== null && (!$itemTag instanceof CompoundTag || $itemTag->getCount() !== 0)){
			return $this->getHiddenItem();
		}
		$table = $this->getStoredTag(self::TAG_LOOT_TABLE);
		if($table === null){
			return VanillaItems::AIR();
		}
		$name = self::readStringTag($table);
		$seedTag = $this->getStoredTag(self::TAG_LOOT_TABLE_SEED);
		$seed = self::readIntegerTag($seedTag);
		if($name === null || ($seedTag !== null && $seed === null)){
			return null;
		}
		$item = ArchaeologyLoot::resolve($name, $seed);
		if($item !== null && !$item->isNull()){
			$this->setHiddenItem($item);
		}
		return $item;
	}

	public function getLootTable() : ?string{
		return $this->getStoredString(self::TAG_LOOT_TABLE);
	}

	public function getLootTableSeed() : ?int{
		return $this->getStoredInteger(self::TAG_LOOT_TABLE_SEED);
	}
}
