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

use pocketmine\block\Block;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\map\MapManager;

class EmptyMap extends Item{

	private bool $locator = false;

	protected function describeState(RuntimeDataDescriber $w) : void{
		$w->bool($this->locator);
	}

	public function isLocator() : bool{ return $this->locator; }

	/**
	 * @return $this
	 */
	public function setLocator(bool $locator) : self{
		$this->locator = $locator;
		return $this;
	}

	public function onClickAir(Player $player, Vector3 $directionVector, array &$returnedItems) : ItemUseResult{
		return $this->open($player, $returnedItems);
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		return $this->open($player, $returnedItems);
	}

	/** @param Item[] $returnedItems */
	private function open(Player $player, array &$returnedItems) : ItemUseResult{
		if($this->isNull() || ($player->hasFiniteResources() && !$player->getInteractionHand()->getInventory($player)->getItemInHand()->equalsExact($this))){
			return ItemUseResult::FAIL;
		}
		$map = MapManager::createFor($player, $this->locator);
		if($map === null){
			return ItemUseResult::FAIL;
		}

		$this->pop();
		$returnedItems[] = $map;
		return ItemUseResult::SUCCESS;
	}
}
