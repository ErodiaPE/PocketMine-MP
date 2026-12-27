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

use pocketmine\block\utils\Ageable;
use pocketmine\block\utils\AgeableTrait;
use pocketmine\block\utils\AquaticPlantTrait;
use pocketmine\block\utils\BlockEventHelper;
use pocketmine\block\utils\SupportType;
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function mt_rand;

class Kelp extends Transparent implements Ageable, Waterloggable{
	use AgeableTrait;
	use AquaticPlantTrait;

	public const MAX_AGE = 25;

	private function canBeSupportedAt(Block $block) : bool{
		$down = $block->getSide(Facing::DOWN);
		return $down->hasSameTypeId($this) ||
			($down->getTypeId() !== BlockTypeIds::MAGMA && $down->getSupportType(Facing::UP) === SupportType::FULL);
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$this->age = mt_rand(0, self::MAX_AGE - 1);
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	/** Grows one segment on top of this one, if possible. */
	private function grow(?Player $player) : bool{
		$world = $this->position->getWorld();
		$up = $this->position->up();
		if($this->age >= self::MAX_AGE || !$world->isInWorld($up->getFloorX(), $up->getFloorY(), $up->getFloorZ())){
			return false;
		}
		$above = $world->getBlock($up);
		if(!$above instanceof Water || !$above->canSupportAquaticPlants()){
			return false;
		}
		return BlockEventHelper::grow($above, (clone $this)->setAge($this->age + 1), $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer){
			$top = $this;
			while(($next = $top->getSide(Facing::UP)) instanceof Kelp){
				$top = $next;
			}
			if($top->grow($player)){
				$item->pop();
			}
			return true;
		}
		return false;
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		//only the topmost segment has water above it, so the others can't grow
		if(mt_rand(1, 100) <= 14){
			$this->grow(null);
		}
	}
}
