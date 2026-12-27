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

use pocketmine\block\utils\AquaticPlantTrait;
use pocketmine\block\utils\SeagrassType;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\event\block\BlockGrowEvent;
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;

class Seagrass extends Transparent implements Waterloggable{
	use AquaticPlantTrait;

	protected SeagrassType $seagrassType = SeagrassType::DEFAULT;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->enum($this->seagrassType);
	}

	public function getSeagrassType() : SeagrassType{ return $this->seagrassType; }

	/** @return $this */
	public function setSeagrassType(SeagrassType $seagrassType) : self{
		$this->seagrassType = $seagrassType;
		return $this;
	}

	private function isHalf(Block $block, SeagrassType $type) : bool{
		return $block instanceof Seagrass && $block->seagrassType === $type;
	}

	private function canBeSupportedAt(Block $block) : bool{
		$down = $block->getSide(Facing::DOWN);
		return match($this->seagrassType){
			SeagrassType::DEFAULT => $down->getSupportType(Facing::UP) === SupportType::FULL,
			SeagrassType::DOUBLE_BOTTOM => $down->getSupportType(Facing::UP) === SupportType::FULL &&
				$this->isHalf($block->getSide(Facing::UP), SeagrassType::DOUBLE_TOP),
			SeagrassType::DOUBLE_TOP => $this->isHalf($down, SeagrassType::DOUBLE_BOTTOM),
		};
	}

	public function getAffectedBlocks() : array{
		$other = match($this->seagrassType){
			SeagrassType::DEFAULT => null,
			SeagrassType::DOUBLE_BOTTOM => [Facing::UP, SeagrassType::DOUBLE_TOP],
			SeagrassType::DOUBLE_TOP => [Facing::DOWN, SeagrassType::DOUBLE_BOTTOM],
		};
		if($other !== null){
			$half = $this->getSide($other[0]);
			if($this->isHalf($half, $other[1])){
				return [$this, $half];
			}
		}
		return parent::getAffectedBlocks();
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if(!($item instanceof Fertilizer) || $this->seagrassType !== SeagrassType::DEFAULT){
			return false;
		}
		$world = $this->position->getWorld();
		$up = $this->position->up();
		if($world->isInWorld($up->getFloorX(), $up->getFloorY(), $up->getFloorZ())){
			$above = $world->getBlock($up);
			if($above instanceof Water && $above->canSupportAquaticPlants()){
				//both events must pass before anything changes, so BlockEventHelper::grow() can't be used here
				$top = new BlockGrowEvent($above, (clone $this)->setSeagrassType(SeagrassType::DOUBLE_TOP), $player);
				$top->call();
				if(!$top->isCancelled()){
					$bottom = new BlockGrowEvent($this, (clone $this)->setSeagrassType(SeagrassType::DOUBLE_BOTTOM), $player);
					$bottom->call();
					if(!$bottom->isCancelled()){
						$world->setBlock($up, $top->getNewState());
						$world->setBlock($this->position, $bottom->getNewState());
						$item->pop();
					}
				}
			}
		}
		return true;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		if(($item->getBlockToolType() & BlockToolType::SHEARS) === 0){
			return [];
		}
		//breaking either half breaks both, so only one of them drops
		return match($this->seagrassType){
			SeagrassType::DEFAULT => [$this->asItem()],
			SeagrassType::DOUBLE_TOP => [$this->asItem()->setCount(2)],
			SeagrassType::DOUBLE_BOTTOM => [],
		};
	}
}
