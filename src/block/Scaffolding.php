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

use pocketmine\block\utils\Fallable;
use pocketmine\block\utils\FallableTrait;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\format\Chunk;
use function min;

class Scaffolding extends Transparent implements Fallable, Waterloggable{
	use FallableTrait {
		onNearbyBlockChange as private startFalling;
	}

	public const MAX_STABILITY = 7;

	/** Horizontal distance to the closest supported column; MAX_STABILITY means unsupported. */
	private int $stability = 0;
	private bool $bottom = false;
	private bool $stabilityCheck = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(0, self::MAX_STABILITY, $this->stability);
		$w->bool($this->bottom);
		$w->bool($this->stabilityCheck);
	}

	public function getStability() : int{ return $this->stability; }

	/** @return $this */
	public function setStability(int $stability) : self{
		if($stability < 0 || $stability > self::MAX_STABILITY){
			throw new \InvalidArgumentException("Stability must be in range 0 ... " . self::MAX_STABILITY);
		}
		$this->stability = $stability;
		return $this;
	}

	public function isBottom() : bool{ return $this->bottom; }

	/** @return $this */
	public function setBottom(bool $bottom) : self{
		$this->bottom = $bottom;
		return $this;
	}

	public function hasStabilityCheck() : bool{ return $this->stabilityCheck; }

	/** @return $this */
	public function setStabilityCheck(bool $stabilityCheck) : self{
		$this->stabilityCheck = $stabilityCheck;
		return $this;
	}

	//collision boxes can't depend on the entity, so only the top platform is solid
	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->trim(Facing::DOWN, 14 / 16)];
	}

	public function getSupportType(int $facing) : SupportType{
		return $facing === Facing::UP ? SupportType::FULL : SupportType::NONE;
	}

	/**
	 * Returns the stability a scaffolding located at the position of $at would have.
	 */
	public function calculateStability(Block $at) : int{
		$below = $at->getSide(Facing::DOWN);
		if($below instanceof Scaffolding){
			$result = $below->stability;
		}elseif($below->getSupportType(Facing::UP) === SupportType::FULL){
			return 0;
		}else{
			$result = self::MAX_STABILITY;
		}
		foreach($at->getHorizontalSides() as $side){
			if($side instanceof Scaffolding){
				$result = min($result, $side->stability + 1);
			}
		}
		return $result;
	}

	private function updateState(Block $at) : void{
		$this->stability = $this->calculateStability($at);
		$this->bottom = $this->stability > 0 && !$at->getSide(Facing::DOWN) instanceof Scaffolding;
		$this->stabilityCheck = false;
	}

	public function canBePlacedAt(Block $blockReplace, Vector3 $clickVector, int $face, bool $isClickedBlock) : bool{
		//The second placement attempt supplies the clicked face, even when the adjacent block is scaffolding.
		return $blockReplace instanceof self ? !$isClickedBlock : parent::canBePlacedAt($blockReplace, $clickVector, $face, $isClickedBlock);
	}

	/**
	 * Returns the first free block when extending the structure from $from, or null if it can't be extended.
	 */
	private function findExtensionTarget(Block $from, int $direction) : ?Block{
		$world = $from->getPosition()->getWorld();
		$target = $from->getPosition()->asVector3();
		$horizontalSteps = 0;
		while($horizontalSteps < self::MAX_STABILITY){
			$target = $target->getSide($direction);
			$x = $target->getFloorX();
			$y = $target->getFloorY();
			$z = $target->getFloorZ();
			//World::useItemOn() only checks these for the block adjacent to the clicked face
			if(!$world->isInWorld($x, $y, $z) || !$world->isChunkLoaded($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE) || $world->isChunkLocked($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)){
				return null;
			}
			$block = $world->getBlockAt($x, $y, $z);
			if(!$block instanceof Scaffolding){
				return $block->canBeReplaced() ? $block : null;
			}
			if($direction !== Facing::UP){
				$horizontalSteps++;
			}
		}
		return null;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if($blockClicked instanceof self && !($player?->isSneakPressed() ?? false)){
			$direction = $player !== null && $face === Facing::UP ? $player->getHorizontalFacing() : Facing::UP;
			$target = $this->findExtensionTarget($blockClicked, $direction);
			if($target === null){
				return false;
			}
			$blockReplace = $target;
		}elseif($blockReplace instanceof self){
			return false;
		}
		$this->updateState($blockReplace);
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onPostPlace() : void{
		if($this->stability === self::MAX_STABILITY){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, 1);
		}
	}

	public function onNearbyBlockChange() : void{
		$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, 1);
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		$previous = clone $this;
		$this->updateState($this);
		if($this->stability === self::MAX_STABILITY){
			if($previous->stability === self::MAX_STABILITY && $this->getSide(Facing::DOWN)->canBeReplaced()){
				$this->startFalling();
			}else{
				$world->useBreakOn($this->position);
			}
		}elseif(!$this->isSameState($previous)){
			$world->setBlock($this->position, $this);
		}
	}

	public function canClimb() : bool{
		return true;
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		if($entity instanceof Living){
			$entity->resetFallDistance();
			$entity->onGround = true;
		}
		return true;
	}

	public function getFuelTime() : int{
		return 50;
	}

	public function getFlameEncouragement() : int{
		return 60;
	}

	public function getFlammability() : int{
		return 20;
	}
}
