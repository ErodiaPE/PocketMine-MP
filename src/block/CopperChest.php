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

/**
 * All Block classes are in here
 */
namespace pocketmine\block;

use pocketmine\block\tile\Chest as TileChest;
use pocketmine\block\utils\CopperMaterial;
use pocketmine\block\utils\CopperTrait;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\player\Player;

class CopperChest extends Chest implements CopperMaterial{
	use CopperTrait{
		onInteract as private interactWithCopper;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($this->interactWithCopper($item, $face, $clickVector, $player, $returnedItems)){
			return true;
		}
		return parent::onInteract($item, $face, $clickVector, $player, $returnedItems);
	}

	protected function canPairWith(Chest $other) : bool{
		return $other instanceof CopperChest && parent::canPairWith($other) &&
			$other->oxidation === $this->oxidation && $other->waxed === $this->waxed;
	}

	protected function syncCopperPair() : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		$other = $tile instanceof TileChest ? $tile->getPair()?->getBlock() : null;
		if($other instanceof CopperChest){
			$world->setBlock($other->position, $other->setOxidation($this->oxidation)->setWaxed($this->waxed));
		}
	}

	public function getFuelTime() : int{ return 0; }
}
