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

namespace pocketmine\item;

use pocketmine\block\ShulkerBox;
use pocketmine\block\utils\DyeColor;
use pocketmine\data\SavedDataLoadingException;
use pocketmine\inventory\transaction\action\DropItemAction;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\BundleTransaction;
use pocketmine\inventory\transaction\TransactionException;
use pocketmine\math\Vector3;
use pocketmine\nbt\NbtException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\player\Player;
use function array_map;
use function array_splice;
use function array_values;
use function count;
use function intdiv;
use function ksort;
use function max;
use function min;

final class Bundle extends Item{
	public const MAX_WEIGHT = 64;
	public const MAX_SLOTS = 64;
	public const TAG_CONTENTS = "storage_item_component_content";
	public const TAG_DYNAMIC_ID = "bundle_id";

	private const NESTED_BUNDLE_WEIGHT = 4;
	private const MAX_NESTING_DEPTH = 16;
	private static int $deserializationDepth = 0;

	/** @var list<Item> Oldest to newest, in Bedrock slot order. */
	private array $contents = [];

	public function __construct(
		ItemIdentifier $identifier,
		string $name,
		private readonly ?DyeColor $color = null
	){
		parent::__construct($identifier, $name);
	}

	public function getColor() : ?DyeColor{
		return $this->color;
	}

	public function getMaxStackSize() : int{
		return 1;
	}

	/** @return list<Item> */
	public function getContents() : array{
		return array_map(static fn(Item $item) => clone $item, $this->contents);
	}

	public function clearContents() : void{
		$this->contents = [];
	}

	public function getContentsWeight() : int{
		$weight = 0;
		foreach($this->contents as $item){
			$weight += self::getItemWeight($item) * $item->getCount();
		}
		return $weight;
	}

	private static function getItemWeight(Item $item) : int{
		if($item instanceof self){
			return self::NESTED_BUNDLE_WEIGHT + $item->getContentsWeight();
		}
		return intdiv(self::MAX_WEIGHT - 1, max(1, $item->getMaxStackSize())) + 1;
	}

	/**
	 * Adds as many items as will fit and returns the inserted count.
	 * The source stack is left untouched.
	 */
	public function addItem(Item $item) : int{
		if($item->isNull() || ($item instanceof ItemBlock && $item->getBlock() instanceof ShulkerBox)){
			return 0;
		}
		$inserted = min(
			$item->getCount(),
			$item->getMaxStackSize(),
			intdiv(max(0, self::MAX_WEIGHT - $this->getContentsWeight()), self::getItemWeight($item))
		);
		if($inserted <= 0){
			return 0;
		}
		for($slot = count($this->contents) - 1; $slot >= 0; --$slot){
			$existing = $this->contents[$slot];
			if($existing->canStackWith($item) && $existing->getCount() + $inserted <= $item->getMaxStackSize()){
				array_splice($this->contents, $slot, 1);
				$this->contents[] = (clone $existing)->setCount($existing->getCount() + $inserted);
				return $inserted;
			}
		}
		if(count($this->contents) >= self::MAX_SLOTS){
			return 0;
		}
		$this->contents[] = (clone $item)->setCount($inserted);
		return $inserted;
	}

	public function removeItem(int $slot, int $count) : ?Item{
		$item = $this->contents[$slot] ?? null;
		if($item === null || $count < 1 || $count > $item->getCount()){
			return null;
		}
		if($count === $item->getCount()){
			array_splice($this->contents, $slot, 1);
		}else{
			$this->contents[$slot] = (clone $item)->setCount($item->getCount() - $count);
		}
		return (clone $item)->setCount($count);
	}

	public function onClickAir(Player $player, Vector3 $directionVector, array &$returnedItems) : ItemUseResult{
		$inventory = $player->getInteractionHand()->getInventory($player);
		$slot = $inventory->getHeldItemIndex();
		$oldBundle = $inventory->getItem($slot);
		if($player->isSpectator() || $this->contents === [] || !$oldBundle->equalsExact($this)){
			return ItemUseResult::FAIL;
		}
		$updatedBundle = clone $this;
		$last = count($this->contents) - 1;
		$item = $updatedBundle->removeItem($last, min($this->contents[$last]->getCount(), $this->contents[$last]->getMaxStackSize()));
		if($item === null){
			return ItemUseResult::FAIL;
		}
		$transaction = new BundleTransaction($player, [
			new SlotChangeAction($inventory, $slot, $oldBundle, $updatedBundle),
			new DropItemAction($item),
		], static fn() : bool => $player->getInteractionHand()->getInventory($player) === $inventory && $inventory->getHeldItemIndex() === $slot);
		try{
			$transaction->execute();
		}catch(TransactionException){
			return ItemUseResult::FAIL;
		}
		return ItemUseResult::SUCCESS;
	}

	protected function serializeCompoundTag(CompoundTag $tag) : void{
		parent::serializeCompoundTag($tag);
		$tag->removeTag(self::TAG_DYNAMIC_ID);
		if($this->contents === []){
			$tag->removeTag(self::TAG_CONTENTS);
			return;
		}
		$items = [];
		foreach($this->contents as $slot => $item){
			$items[] = $item->nbtSerialize($slot);
		}
		$tag->setTag(self::TAG_CONTENTS, new ListTag($items));
	}

	protected function deserializeCompoundTag(CompoundTag $tag) : void{
		parent::deserializeCompoundTag($tag);
		$tag->removeTag(self::TAG_DYNAMIC_ID);
		$this->contents = [];
		$list = $tag->getTag(self::TAG_CONTENTS);
		if(!$list instanceof ListTag || self::$deserializationDepth >= self::MAX_NESTING_DEPTH){
			return;
		}
		++self::$deserializationDepth;
		try{
			$items = [];
			foreach($list->getValue() as $itemTag){
				if(!$itemTag instanceof CompoundTag){
					continue;
				}
				try{
					$slot = $itemTag->getByte("Slot", -1);
					if($slot < 0 || $slot >= self::MAX_SLOTS || isset($items[$slot])){
						continue;
					}
					$item = Item::nbtDeserialize($itemTag);
					if(!$item->isNull()){
						$items[$slot] = $item;
					}
				}catch(NbtException | SavedDataLoadingException){
					continue;
				}
			}
			ksort($items);
			$this->contents = array_values($items);
		}finally{
			--self::$deserializationDepth;
		}
	}
}
