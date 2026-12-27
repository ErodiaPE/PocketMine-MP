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

use pocketmine\block\inventory\DoubleChestInventory;
use pocketmine\block\inventory\EnderChestInventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\action\DropItemAction;
use pocketmine\inventory\transaction\action\SlotChangeAction;

/** @internal Commits workstation results and window returns before notifying observers. */
class WorkstationTransaction extends InventoryTransaction{
	private bool $executing = false;

	public function execute() : void{
		if($this->executing){
			throw new TransactionValidationException("Workstation transaction is already running");
		}
		$this->executing = true;
		try{
			parent::execute();
		}finally{
			$this->executing = false;
		}
	}

	protected function prepareActions() : void{
		parent::prepareActions();
		// Both transaction and drop listeners can change the window or its contents.
		$this->validate();
		$this->checkSourceSlots();
	}

	/** A later slot validator may have changed an earlier slot. Do not invoke callbacks again here. */
	final protected function checkSourceSlots() : void{
		foreach($this->actions as $action){
			if($action instanceof SlotChangeAction && !$action->getInventory()->getItem($action->getSlot())->equalsExact($action->getSourceItem())){
				throw new TransactionValidationException("Source slot changed during validation");
			}
		}
	}

	protected function executeActions() : void{
		$changes = [];
		$drops = [];
		foreach($this->actions as $action){
			if($action instanceof SlotChangeAction){
				$inventory = $action->getInventory();
				if($inventory instanceof EnderChestInventory){
					$inventory = $inventory->getEnderInventory();
				}
				if(!$inventory instanceof SimpleInventory && !$inventory instanceof DoubleChestInventory){
					throw new TransactionValidationException("Unsupported inventory");
				}
				$changes[] = [$inventory, $action->getSlot(), $action->getTargetItem()];
			}elseif($action instanceof DropItemAction){
				$drops[] = $action;
			}else{
				throw new TransactionValidationException("Unsupported workstation action");
			}
		}
		SimpleInventory::applySlotChanges($changes);
		foreach($drops as $drop){
			$drop->execute($this->source);
		}
	}
}
