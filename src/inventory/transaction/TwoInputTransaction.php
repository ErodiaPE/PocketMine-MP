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

namespace pocketmine\inventory\transaction;

use pocketmine\block\Block;
use pocketmine\block\inventory\BlockInventory;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\action\DropItemAction;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\item\Item;
use function count;

/** @internal Shared validation for temporary two-slot workstations. */
abstract class TwoInputTransaction extends WorkstationTransaction{
	/** @param class-string<Block> $blockClass */
	protected function validateWindow(BlockInventory&Inventory $window, string $blockClass) : void{
		if($this->source->getCurrentWindow() !== $window){
			throw new TransactionValidationException("Workstation window is no longer open");
		}

		$holder = $window->getHolder();
		$world = $this->source->getWorld();
		if(!$holder->isValid() || $holder->getWorld() !== $world ||
			!$world->isInLoadedTerrain($holder) ||
			!($world->getBlock($holder, cached: false, addToCache: false) instanceof $blockClass)){
			throw new TransactionValidationException("Workstation block is no longer available");
		}
		if($this->source->isSpectator() ||
			!$this->source->canInteract($holder->add(0.5, 0.5, 0.5), $this->source->isCreative() ? 13 : 7)){
			throw new TransactionValidationException("Workstation block is outside interaction range");
		}

		$this->squashDuplicateSlotChanges();
	}

	/** @param array<int, Item> $remainingInputs Expected contents of each consumed slot. */
	protected function validateResult(Inventory $window, array $remainingInputs, Item $result) : void{
		$outputActions = [];
		foreach($this->actions as $action){
			if($action instanceof DropItemAction){
				$outputActions[] = $action;
				continue;
			}
			if(!$action instanceof SlotChangeAction || !$action->getInventory() instanceof SimpleInventory){
				throw new TransactionValidationException("Unsupported workstation action");
			}
			if($action->getInventory() === $window){
				$action->validate($this->source);
				$slot = $action->getSlot();
				$remaining = $remainingInputs[$slot] ?? null;
				$target = $action->getTargetItem();
				if($remaining === null || ($remaining->isNull() ? !$target->isNull() : !$target->equalsExact($remaining))){
					throw new TransactionValidationException("Incorrect consumption from workstation slot $slot");
				}
				unset($remainingInputs[$slot]);
			}else{
				$outputActions[] = $action;
			}
		}
		if(count($remainingInputs) !== 0){
			throw new TransactionValidationException("Workstation inputs were not consumed");
		}

		$needed = [];
		$available = [];
		$this->matchItemsForActions($outputActions, $needed, $available);
		$remainingCount = $result->getCount();
		foreach($needed as $stack){
			if(!$stack->canStackWith($result)){
				throw new TransactionValidationException("Transaction does not deliver exactly the workstation result");
			}
			$remainingCount -= $stack->getCount();
		}
		if(count($available) !== 0 || $remainingCount !== 0){
			throw new TransactionValidationException("Transaction does not deliver exactly the workstation result");
		}
	}
}
