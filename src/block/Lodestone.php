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

namespace pocketmine\block;

use pocketmine\block\tile\Lodestone as LodestoneTile;
use pocketmine\item\Compass;
use pocketmine\item\Item;
use pocketmine\player\Player;
use pocketmine\world\LodestoneTracking;

final class Lodestone extends Opaque{

	/**
	 * @param Item[] &$returnedItems
	 */
	public function bindCompass(Item &$item, Player $player, array &$returnedItems) : bool{
		if(!$item instanceof Compass || $item->isNull() || !$player->getInteractionHand()->getInventory($player)->getItemInHand()->equalsExact($item)){
			return false;
		}

		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof LodestoneTile){
			return false;
		}

		$handle = LodestoneTracking::forServer($world->getServer())->track($tile);
		Compass::bindToLodestone($item, $handle, $player->hasFiniteResources(), $returnedItems);
		return true;
	}
}
