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

use pocketmine\block\Grindstone;
use pocketmine\block\inventory\GrindstoneInventory;
use pocketmine\crafting\GrindstoneRecipe;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\player\Player;
use function count;
use function intdiv;
use function mt_rand;

final class GrindstoneTransaction extends InventoryTransaction{

	private int $experience = 0;

	public function __construct(Player $source, private readonly GrindstoneInventory $grindstone){
		parent::__construct($source);
	}

	public function validate() : void{
		if($this->source->getCurrentWindow() !== $this->grindstone){
			throw new TransactionValidationException("Grindstone window is no longer open");
		}

		$holder = $this->grindstone->getHolder();
		$world = $this->source->getWorld();
		if(!$holder->isValid() || $holder->getWorld() !== $world ||
			!$world->isInLoadedTerrain($holder) ||
			!($world->getBlock($holder, cached: false, addToCache: false) instanceof Grindstone)){
			throw new TransactionValidationException("Grindstone block is no longer available");
		}
		if($this->source->isSpectator() ||
			!$this->source->canInteract($holder->add(0.5, 0.5, 0.5), $this->source->isCreative() ? 13 : 7)){
			throw new TransactionValidationException("Grindstone block is outside interaction range");
		}

		$this->squashDuplicateSlotChanges();
		$first = $this->grindstone->getItem(GrindstoneInventory::SLOT_INPUT);
		$second = $this->grindstone->getItem(GrindstoneInventory::SLOT_ADDITIONAL);
		$recipe = GrindstoneRecipe::calculate($first, $second);
		if($recipe === null){
			throw new TransactionValidationException("Invalid grindstone inputs");
		}
		[$result, $experience] = $recipe;

		$remainingInputs = [];
		foreach([$first, $second] as $slot => $input){
			if(!$input->isNull()){
				$remainingInputs[$slot] = $input->setCount($input->getCount() - 1);
			}
		}

		$outputActions = [];
		foreach($this->actions as $action){
			if(!$action instanceof SlotChangeAction){
				throw new TransactionValidationException("Grindstone requests may only change inventory slots");
			}
			if($action->getInventory() === $this->grindstone){
				$action->validate($this->source);
				$slot = $action->getSlot();
				$remaining = $remainingInputs[$slot] ?? null;
				$target = $action->getTargetItem();
				if($remaining === null || ($remaining->isNull() ? !$target->isNull() : !$target->equalsExact($remaining))){
					throw new TransactionValidationException("Incorrect consumption from grindstone slot $slot");
				}
				unset($remainingInputs[$slot]);
			}else{
				$outputActions[] = $action;
			}
		}
		if(count($remainingInputs) !== 0){
			throw new TransactionValidationException("Grindstone inputs were not consumed");
		}

		$needed = [];
		$available = [];
		$this->matchItemsForActions($outputActions, $needed, $available);
		if(count($available) !== 0 || count($needed) !== 1 || !$needed[0]->equalsExact($result)){
			throw new TransactionValidationException("Transaction does not deliver exactly the grindstone result");
		}
		$this->experience = $experience;
	}

	protected function callExecuteEvent() : bool{
		if(!parent::callExecuteEvent()){
			return false;
		}
		$this->validate();
		return true;
	}

	public function execute() : void{
		parent::execute();
		if($this->experience > 0 && $this->source->hasFiniteResources()){
			$holder = $this->grindstone->getHolder();
			if($holder->isValid()){
				$holder->getWorld()->dropExperience($holder->add(0.5, 0.5, 0.5), mt_rand(intdiv($this->experience + 1, 2), $this->experience));
			}
		}
	}
}
