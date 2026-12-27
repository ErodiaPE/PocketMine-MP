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

use pocketmine\block\utils\WoodMaterial;
use pocketmine\block\utils\WoodTypeTrait;
use pocketmine\entity\Entity;
use pocketmine\entity\projectile\Arrow;
use pocketmine\math\Axis;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;

class WoodenButton extends Button implements WoodMaterial{
	use WoodTypeTrait;

	protected function getActivationTime() : int{
		return 30;
	}

	public function hasEntityCollision() : bool{
		return !$this->pressed;
	}

	private function getArrowActivationBox() : AxisAlignedBB{
		$box = AxisAlignedBB::one()->trim($this->facing, 14 / 16);
		switch(Facing::axis($this->facing)){
			case Axis::X:
				$box->squash(Axis::Y, 6 / 16)->squash(Axis::Z, 5 / 16);
				break;
			case Axis::Y:
				$box->squash(Axis::X, 5 / 16)->squash(Axis::Z, 6 / 16);
				break;
			case Axis::Z:
				$box->squash(Axis::X, 5 / 16)->squash(Axis::Y, 6 / 16);
				break;
		}

		// An arrow's position can lie exactly on the surface of the supporting block.
		return $box->offset($this->position->x, $this->position->y, $this->position->z)->expand(0.001, 0.001, 0.001);
	}

	public function onEntityInside(Entity $entity) : bool{
		if(!$this->pressed && $entity instanceof Arrow && !$entity->isClosed() && !$entity->isFlaggedForDespawn() &&
			$this->getArrowActivationBox()->intersectsWith($entity->getBoundingBox())){
			$this->press();
		}
		return true;
	}

	/** @internal */
	public function onArrowPassed(Vector3 $start, Vector3 $end) : void{
		if(!$this->pressed){
			$box = $this->getArrowActivationBox();
			if($box->isVectorInside($start) || $box->calculateIntercept($start, $end) !== null){
				$this->press();
			}
		}
	}

	/** @internal */
	public function scheduleReleaseCheck() : void{
		if($this->pressed){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, $this->getActivationTime());
		}
	}

	public function onScheduledUpdate() : void{
		if($this->pressed){
			$world = $this->position->getWorld();
			foreach($world->getNearbyEntities($this->getArrowActivationBox()) as $entity){
				if($entity instanceof Arrow && !$entity->isClosed() && !$entity->isFlaggedForDespawn()){
					$this->scheduleReleaseCheck();
					return;
				}
			}
		}
		parent::onScheduledUpdate();
	}

	public function getFuelTime() : int{
		return $this->woodType->isFlammable() ? 100 : 0;
	}
}
