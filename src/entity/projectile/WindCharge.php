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

namespace pocketmine\entity\projectile;

use pocketmine\event\entity\ProjectileHitEvent;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\math\VoxelRayTrace;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\player\Player;
use pocketmine\world\particle\WindChargeBurstParticle;
use pocketmine\world\sound\WindChargeBurstSound;

class WindCharge extends Throwable{
	protected float $damage = 1.0;

	public static function getNetworkTypeId() : string{ return EntityIds::WIND_CHARGE_PROJECTILE; }

	protected function getInitialGravity() : float{ return 0.0; }

	protected function getInitialDragMultiplier() : float{ return 0.0; }

	protected function getInitialKnockbackForce() : float{ return 0.0; }

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);
		if($this->ticksLived >= 100){
			$this->flagForDespawn();
		}
		return $hasUpdate;
	}

	protected function onHit(ProjectileHitEvent $event) : void{
		$world = $this->getWorld();
		$hit = $event->getRayTraceResult()->getHitVector();
		$world->addParticle($hit, new WindChargeBurstParticle());
		$world->addSound($hit, new WindChargeBurstSound());

		// Move the ray origin just outside the impacted surface.
		$origin = $hit->subtractVector($this->motion->normalize()->multiply(0.01));
		$radius = WindChargeImpulse::RADIUS;
		$bounds = new AxisAlignedBB($origin->x - $radius, $origin->y - $radius, $origin->z - $radius, $origin->x + $radius, $origin->y + $radius, $origin->z + $radius);
		$owner = $this->getOwningEntity();
		foreach($world->getNearbyEntities($bounds, $this) as $entity){
			if($entity->isClosed() || $entity->isFlaggedForDespawn() || !$entity->isAlive() || ($entity instanceof Player && $entity->isSpectator()) || $this->isPlayerDamageBlocked($entity, $owner)){
				continue;
			}

			$feet = $entity->getPosition();
			$center = $feet->add(0, $entity->getSize()->getHeight() / 2, 0);
			$impulse = WindChargeImpulse::calculate($origin, $feet, $center);
			if($impulse === null || !$this->isBurstPathClear($origin, $center)){
				continue;
			}

			if($entity->setMotion($entity->getMotion()->addVector($impulse)) && !$entity->isClosed() && $entity->getWorld() === $world){
				if($entity === $owner && $entity instanceof Player && $impulse->y > 0 && $entity->getMotion()->y > 0){
					$entity->setWindChargeFallProtection($feet->y);
				}
			}
		}
	}

	private function isBurstPathClear(Vector3 $origin, Vector3 $target) : bool{
		if($origin->equals($target)){
			return true;
		}

		$world = $this->getWorld();
		foreach(VoxelRayTrace::betweenPoints($origin, $target) as $point){
			if($world->getBlock($point)->calculateIntercept($origin, $target) !== null){
				return false;
			}
		}
		return true;
	}
}
