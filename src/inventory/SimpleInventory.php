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

namespace pocketmine\inventory;

use pocketmine\block\inventory\DoubleChestInventory;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use function spl_object_id;

/**
 * This class provides a complete implementation of a regular inventory.
 */
class SimpleInventory extends BaseInventory{
	/**
	 * @var \SplFixedArray|(Item|null)[]
	 * @phpstan-var \SplFixedArray<Item|null>
	 */
	protected \SplFixedArray $slots;

	private static int $nextContentsRevision = 1;
	private int $contentsRevision = 0;

	public function __construct(int $size){
		$this->slots = new \SplFixedArray($size);
		parent::__construct();
	}

	/**
	 * Returns the size of the inventory.
	 */
	public function getSize() : int{
		return $this->slots->getSize();
	}

	public function getItem(int $index) : Item{
		return $this->slots[$index] !== null ? clone $this->slots[$index] : VanillaItems::AIR();
	}

	/**
	 * Returns a number which changes every time the contents are changed. It's unique to this inventory, unless its
	 * contents were never changed, in which case it's 0.
	 * @internal
	 */
	final public function getContentsRevision() : int{
		return $this->contentsRevision;
	}

	protected function internalSetItem(int $index, Item $item) : void{
		$this->contentsRevision = self::$nextContentsRevision++;
		$this->slots[$index] = $item->isNull() ? null : $item;
	}

	/**
	 * Commit validated changes before a listener can close the window or edit another slot.
	 * @internal
	 * @param list<array{SimpleInventory|DoubleChestInventory, int, Item}> $changes
	 */
	public static function applySlotChanges(array $changes) : void{
		$writes = [];
		$notifications = [];
		foreach($changes as [$inventory, $slot, $item]){
			$before = $inventory->getItem($slot);
			if($inventory instanceof DoubleChestInventory){
				$notifications[] = [$inventory, $slot, $before];
				$left = $inventory->getLeftSide();
				if($slot < $left->getSize()){
					$inventory = $left;
				}else{
					$slot -= $left->getSize();
					$inventory = $inventory->getRightSide();
				}
			}
			$key = spl_object_id($inventory) . "@" . $slot;
			if(isset($writes[$key])){
				throw new TransactionValidationException("Duplicate storage slot");
			}
			$writes[$key] = [$inventory, $slot, $item];
			$notifications[] = [$inventory, $slot, $before];
		}
		foreach($writes as [$inventory, $slot, $item]){
			$inventory->internalSetItem($slot, clone $item);
		}
		foreach($notifications as [$inventory, $slot, $before]){
			$inventory->onSlotChange($slot, $before);
		}
	}

	/**
	 * @return Item[]
	 * @phpstan-return array<int, Item>
	 */
	public function getContents(bool $includeEmpty = false) : array{
		$contents = [];

		foreach($this->slots as $i => $slot){
			if($slot !== null){
				$contents[$i] = clone $slot;
			}elseif($includeEmpty){
				$contents[$i] = VanillaItems::AIR();
			}
		}

		return $contents;
	}

	protected function internalSetContents(array $items) : void{
		$this->contentsRevision = self::$nextContentsRevision++;
		for($i = 0, $size = $this->getSize(); $i < $size; ++$i){
			if(!isset($items[$i]) || $items[$i]->isNull()){
				$this->slots[$i] = null;
			}else{
				$this->slots[$i] = clone $items[$i];
			}
		}
	}

	protected function getMatchingItemCount(int $slot, Item $test, bool $checkTags) : int{
		$slotItem = $this->slots[$slot];
		return $slotItem !== null && $slotItem->equals($test, true, $checkTags) ? $slotItem->getCount() : 0;
	}

	public function isSlotEmpty(int $index) : bool{
		return $this->slots[$index] === null || $this->slots[$index]->isNull();
	}
}
