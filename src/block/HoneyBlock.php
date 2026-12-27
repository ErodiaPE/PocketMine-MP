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
use pocketmine\entity\Entity;
use pocketmine\math\Axis;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\player\Player;
use function abs;

//walking and jumping slowness are handled by the client
class HoneyBlock extends Transparent{
	private const SLIDE_SPEED = -0.05;

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->squash(Axis::X, 1 / 16)->squash(Axis::Z, 1 / 16)->trim(Facing::UP, 1 / 16)];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::CENTER;
	}

	public function getFrictionFactor() : float{
		return 0.8;
	}

	public function onEntityLand(Entity $entity) : ?float{
		$entity->setFallDistance($entity->getFallDistance() * 0.2);
		return null;
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		$motion = $entity->getMotion();
		$location = $entity->getLocation();
		$reach = 7 / 16 + $entity->getSize()->getWidth() / 2;
		if(
			!$entity->onGround &&
			$motion->y < -0.08 &&
			$location->y <= $this->position->y + 15 / 16 &&
			(abs($location->x - $this->position->x - 0.5) + 1e-7 > $reach || abs($location->z - $this->position->z - 0.5) + 1e-7 > $reach)
		){
			$entity->resetFallDistance();
			if(!$entity instanceof Player){ //players simulate their own movement
				$entity->setMotion($motion->withComponents(null, self::SLIDE_SPEED, null));
			}
		}
		return true;
	}
}
