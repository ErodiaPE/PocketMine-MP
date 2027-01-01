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

use pocketmine\block\utils\BlockEventHelper;
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function shuffle;

final class RedShrub extends Flower{
	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer){
			$faces = Facing::HORIZONTAL;
			shuffle($faces);
			foreach($faces as $side){
				$neighbor = $this->getSide($side);
				$pos = $neighbor->getPosition();
				if($neighbor->getTypeId() === BlockTypeIds::AIR &&
					$pos->getWorld()->isInWorld($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()) &&
					$this->canBePlacedAt($neighbor, Vector3::zero(), Facing::UP, false)){
					if(BlockEventHelper::grow($neighbor, VanillaBlocks::RED_SHRUB(), $player)){
						$item->pop();
						return true;
					}
					return false;
				}
			}

			return false;
		}

		return parent::onInteract($item, $face, $clickVector, $player, $returnedItems);
	}
}
