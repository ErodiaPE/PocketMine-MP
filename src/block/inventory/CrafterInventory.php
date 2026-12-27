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

namespace pocketmine\block\inventory;

use pocketmine\block\Crafter;
use pocketmine\block\tile\Crafter as TileCrafter;
use pocketmine\crafting\CraftingGrid;
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\ShapelessRecipe;
use pocketmine\crafting\ShapelessRecipeType;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\action\validator\CallbackSlotValidator;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\Item;
use pocketmine\world\Position;
use function max;
use function min;

class CrafterInventory extends SimpleInventory implements BlockInventory{
	use BlockInventoryTrait;

	private int $disabledSlots = 0;

	public function __construct(Position $holder){
		$this->holder = $holder;
		parent::__construct(9);
		$this->validators->add(new CallbackSlotValidator(
			fn(Inventory $inventory, Item $item, int $slot) : ?TransactionValidationException => $this->isSlotDisabled($slot) && !$item->isNull() ?
				new TransactionValidationException("Crafter slot $slot is disabled") :
				null
		));
	}

	/** Returns the live tile holding this inventory, if the crafter still exists. */
	public function getTile() : ?TileCrafter{
		if(!$this->holder->isValid()){
			return null;
		}

		$world = $this->holder->getWorld();
		$tile = $world->getTile($this->holder);
		return $tile instanceof TileCrafter &&
			!$tile->isClosed() &&
			$tile->getInventory() === $this &&
			$world->getBlock($this->holder) instanceof Crafter ? $tile : null;
	}

	/** Bitmask, bit N set means slot N is disabled. */
	public function getDisabledSlots() : int{ return $this->disabledSlots; }

	public function setDisabledSlots(int $disabledSlots) : void{
		$this->disabledSlots = $disabledSlots & 0x1ff;
		foreach($this->getContents() as $slot => $_){
			$this->disabledSlots &= ~(1 << $slot);
		}
	}

	public function isSlotDisabled(int $slot) : bool{
		return $this->slotExists($slot) && ($this->disabledSlots & (1 << $slot)) !== 0;
	}

	public function setSlotDisabled(int $slot, bool $disabled) : bool{
		if(!$this->slotExists($slot) || ($disabled && !$this->isSlotEmpty($slot))){
			return false;
		}
		if($disabled){
			$this->disabledSlots |= 1 << $slot;
		}else{
			$this->disabledSlots &= ~(1 << $slot);
		}
		return true;
	}

	public function getAddableItemQuantity(Item $item) : int{
		$limit = min($this->getMaxStackSize(), $item->getMaxStackSize());
		$capacity = 0;
		foreach($this->getContents(true) as $slot => $existing){
			if(!$this->isSlotDisabled($slot) && ($existing->isNull() || $existing->canStackWith($item))){
				$capacity += max(0, $limit - $existing->getCount());
			}
		}
		return min($capacity, $item->getCount());
	}

	public function addItem(Item ...$slots) : array{
		$leftovers = [];
		$contents = $this->getContents(true);
		$changed = false;
		foreach($slots as $item){
			if($item->isNull()){
				continue;
			}
			$remaining = $item->getCount();
			$limit = min($this->getMaxStackSize(), $item->getMaxStackSize());
			// Spread items across empty slots first, then balance matching stacks.
			while($remaining > 0){
				$bestSlot = null;
				$bestCount = $limit;
				foreach($contents as $slot => $existing){
					if(!$this->isSlotDisabled($slot) && $existing->getCount() < $bestCount &&
						($existing->isNull() || $existing->canStackWith($item))){
						$bestSlot = $slot;
						$bestCount = $existing->getCount();
					}
				}
				if($bestSlot === null){
					break;
				}
				$contents[$bestSlot] = (clone $item)->setCount($bestCount + 1);
				--$remaining;
				$changed = true;
			}
			if($remaining > 0){
				$leftovers[] = (clone $item)->setCount($remaining);
			}
		}
		if($changed){
			$this->setContents($contents);
		}
		return $leftovers;
	}

	/** @return list<Item> The complete result of one craft, including any recipe byproducts */
	public function craftOnce(CraftingManager $manager) : array{
		$contents = $this->getContents();
		$grid = new class(CraftingGrid::SIZE_BIG) extends CraftingGrid{};
		$inputCount = 0;
		foreach($contents as $slot => $item){
			if(!$this->isSlotDisabled($slot)){
				$grid->setItem($slot, (clone $item)->setCount(1));
				++$inputCount;
			}
		}
		if($inputCount === 0){
			return [];
		}

		foreach($manager->getCraftingRecipeIndex() as $recipe){
			if($recipe instanceof ShapelessRecipe && ($recipe->getType() !== ShapelessRecipeType::CRAFTING || $recipe->getIngredientCount() !== $inputCount)){
				continue;
			}
			if(!$recipe->matchesCraftingGrid($grid)){
				continue;
			}
			$results = $recipe->getResultsFor($grid);
			if($results === []){
				continue;
			}

			foreach($contents as $slot => $item){
				if(!$this->isSlotDisabled($slot)){
					$item->setCount($item->getCount() - 1);
				}
			}
			$this->setContents($contents);
			return $results;
		}
		return [];
	}
}
