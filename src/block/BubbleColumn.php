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

use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityExtinguishEvent;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function max;
use function min;

/**
 * A water source carrying bubbles, which pushes entities up (soul sand) or drags them down (magma).
 */
class BubbleColumn extends Transparent{
	protected bool $dragDown = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->dragDown);
	}

	public function isDragDown() : bool{ return $this->dragDown; }

	/** @return $this */
	public function setDragDown(bool $dragDown) : self{
		$this->dragDown = $dragDown;
		return $this;
	}

	/**
	 * Returns the direction of the column which the given block can hold up, or null if it can't hold one.
	 */
	public static function getDragDownAbove(Block $below) : ?bool{
		if($below instanceof BubbleColumn){
			return $below->dragDown;
		}
		return match($below->getTypeId()){
			BlockTypeIds::SOUL_SAND => false,
			BlockTypeIds::MAGMA => true,
			default => null
		};
	}

	public function canBePlacedAt(Block $blockReplace, Vector3 $clickVector, int $face, bool $isClickedBlock) : bool{
		return $blockReplace instanceof Water && $blockReplace->isSource() &&
			self::getDragDownAbove($blockReplace->getSide(Facing::DOWN)) !== null;
	}

	public function onNearbyBlockChange() : void{
		$world = $this->position->getWorld();
		$dragDown = self::getDragDownAbove($this->getSide(Facing::DOWN));
		if($dragDown === null){
			$world->setBlock($this->position, VanillaBlocks::WATER());
			return;
		}
		//setting the block updates the water above, which extends the column by itself
		if($dragDown !== $this->dragDown){
			$this->dragDown = $dragDown;
			$world->setBlock($this->position, $this);
		}
	}

	public function onBreak(Item $item, ?Player $player = null, array &$returnedItems = []) : bool{
		$this->position->getWorld()->setBlock($this->position, VanillaBlocks::WATER());
		return true;
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		$entity->resetFallDistance();
		if($entity->isOnFire()){
			$entity->extinguish(EntityExtinguishEvent::CAUSE_WATER);
		}
		//players simulate bubble columns client-side, sending them motion would fight with that
		if(!($entity instanceof Player) && $entity->canBeMovedByCurrents()){
			$motion = $entity->getMotion();
			$surface = $this->getSide(Facing::UP)->getTypeId() === BlockTypeIds::AIR;
			$y = $this->dragDown ?
				max($surface ? -0.9 : -0.3, $motion->y - 0.03) :
				min($surface ? 1.8 : 0.7, $motion->y + ($surface ? 0.1 : 0.06));
			$entity->setMotion(new Vector3($motion->x, $y, $motion->z));
		}
		return true;
	}

	public function canBeReplaced() : bool{
		return true;
	}

	public function isSolid() : bool{
		return false;
	}

	public function getLightFilter() : int{
		return 2;
	}

	protected function recalculateCollisionBoxes() : array{
		return [];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}
}
