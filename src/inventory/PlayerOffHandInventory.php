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

use pocketmine\entity\Human;
use pocketmine\inventory\transaction\action\validator\CallbackSlotValidator;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\player\Player;
use function in_array;

final class PlayerOffHandInventory extends SimpleInventory{
	private Human $holder;

	public function __construct(Human $player){
		$this->holder = $player;
		parent::__construct(1);

		//Apply the same rules to inventory transfers and the swap key. Direct plugin writes and NBT loads
		//don't go through transaction validation, so existing items can always be retrieved.
		if($player instanceof Player && !$player->getServer()->getExperiments()->isEnabled(BedrockExperiments::OFFHAND_PARITY)){
			$this->validators->add(new CallbackSlotValidator(static function(Inventory $inventory, Item $item, int $slot) : ?TransactionValidationException{
				//Custom item definitions may opt into off-hand use independently of this experiment.
				$id = $item->getTypeId();
				if($id >= ItemTypeIds::FIRST_UNUSED_ITEM_ID || in_array($id, [
					ItemTypeIds::ARROW, ItemTypeIds::FILLED_MAP, ItemTypeIds::TOTEM, ItemTypeIds::NAUTILUS_SHELL, ItemTypeIds::FIREWORK_ROCKET, ItemTypeIds::SHIELD
				], true)){
					return null;
				}
				//Allow partial withdrawals of items loaded from a save or placed by a plugin.
				$current = $inventory->getItem($slot);
				if($item->getCount() < $current->getCount() && $item->equals($current)){
					return null;
				}
				return new TransactionValidationException("This item requires Off-hand Parity");
			}));
		}
	}

	public function getHolder() : Human{ return $this->holder; }

	public function getHeldItemIndex() : int{
		return 0;
	}

	public function getItemInHand() : Item{
		return $this->getItem(0);
	}

	public function setItemInHand(Item $item) : void{
		$this->setItem(0, $item);
	}
}
