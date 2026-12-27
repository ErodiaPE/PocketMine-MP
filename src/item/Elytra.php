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

use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\TransactionException;
use pocketmine\inventory\transaction\WorkstationTransaction;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function min;

final class Elytra extends Durable{

	public function canGlide() : bool{
		return !$this->isNull() && $this->getDamage() < $this->getMaxDurability() - 1;
	}

	/** Leave the last durability point for repair. */
	public function applyFlightDamage(int $seconds) : bool{
		return $seconds > 0 && $this->canGlide() && $this->applyDamage(min($seconds, $this->getMaxDurability() - 1 - $this->getDamage()));
	}

	public function onClickAir(Player $player, Vector3 $directionVector, array &$returnedItems) : ItemUseResult{
		$hand = $player->getInteractionHand()->getInventory($player);
		$armor = $player->getArmorInventory();
		if($this->getCount() !== 1 || $player->isSpectator() || !$hand->getItemInHand()->equalsExact($this)){
			return ItemUseResult::FAIL;
		}
		$chest = $armor->getChestplate();
		try{
			(new WorkstationTransaction($player, [
				new SlotChangeAction($hand, $hand->getHeldItemIndex(), $this, $chest),
				new SlotChangeAction($armor, ArmorInventory::SLOT_CHEST, $chest, $this)
			]))->execute();
		}catch(TransactionException){
			return ItemUseResult::FAIL;
		}
		return ItemUseResult::SUCCESS;
	}

	public function getMaxDurability() : int{
		return 432;
	}

	public function getMaxStackSize() : int{
		return 1;
	}
}
