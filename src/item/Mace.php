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

use pocketmine\entity\Attribute;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\math\VoxelRayTrace;
use pocketmine\player\Player;
use pocketmine\world\particle\MaceSmashGroundParticle;
use pocketmine\world\particle\WindChargeBurstParticle;
use pocketmine\world\sound\MaceSmashSound;
use pocketmine\world\World;
use function max;
use function min;

final class Mace extends Tool{
	private const SMASH_RADIUS = 2.5;
	private const SMASH_HORIZONTAL_FORCE = 0.6;
	private const SMASH_VERTICAL_FORCE = 0.5216;
	private const WIND_BURST_RADIUS = 6.0;
	private const WIND_BURST_LAUNCH_SPEEDS = [1 => 1.10, 2 => 1.63, 3 => 2.06];

	public function getMaxDurability() : int{
		return 501;
	}

	public function getEnchantability() : int{
		return 15;
	}

	public function getAttackPoints() : int{
		return 6;
	}

	public function getSmashDamage(float $distance) : float{
		if($distance <= 1.5){
			return 0;
		}
		return 4 * min(3, $distance) + 2 * min(5, max(0, $distance - 3)) + max(0, $distance - 8)
			+ 0.5 * $distance * $this->getEnchantmentLevel(VanillaEnchantments::DENSITY());
	}

	public function getArmorPenetration() : float{
		return min(1, max(0, 0.15 * $this->getEnchantmentLevel(VanillaEnchantments::BREACH())));
	}

	/** @internal Only called for a successful smash. */
	public function onSmash(Player $attacker, Entity $victim, ?float $fallDistance = null) : void{
		$heavy = ($fallDistance ?? $attacker->getFallDistance()) > 5;
		$attacker->resetFallDistance();
		$burst = min(3, $this->getEnchantmentLevel(VanillaEnchantments::WIND_BURST()));
		$launchSpeed = self::WIND_BURST_LAUNCH_SPEEDS[$burst] ?? 0.0;
		$attacker->setMotion($attacker->getMotion()->withComponents(null, $launchSpeed, null));

		$center = $victim->getPosition();
		$world = $victim->getWorld();
		$onGround = $victim->isOnGround();
		$world->addSound($center, new MaceSmashSound($onGround, $heavy));
		if($onGround){
			// A target can be standing on the edge of a block with air directly below its centre.
			$support = new AxisAlignedBB($center->x - 0.001, $center->y - 0.025, $center->z - 0.001, $center->x + 0.001, $center->y, $center->z + 0.001);
			if($world->getBlockCollisionBoxes($support) !== []){
				$world->addParticle($center, new MaceSmashGroundParticle());
			}
		}

		foreach($world->getNearbyEntities($victim->getBoundingBox()->expandedCopy(self::SMASH_RADIUS, self::SMASH_RADIUS, self::SMASH_RADIUS), $victim) as $nearby){
			if($nearby === $attacker || !self::canPushEntity($nearby, $world)){
				continue;
			}
			$delta = $nearby->getPosition()->subtractVector($center);
			$resistance = $nearby instanceof Living ? $nearby->getAttributeMap()->get(Attribute::KNOCKBACK_RESISTANCE)?->getValue() ?? 0.0 : 0.0;
			$horizontal = new Vector3($delta->x, 0, $delta->z);
			// A hitbox can intersect the search box with its centre beyond the zero-force distance.
			$push = $horizontal->normalize()->multiply((self::SMASH_RADIUS - $delta->length()) * self::SMASH_HORIZONTAL_FORCE);
			$impulse = $push->withComponents(null, self::SMASH_VERTICAL_FORCE, null)->multiply(1 - $resistance);
			$nearby->setMotion($nearby->getMotion()->addVector($impulse));
		}

		if($launchSpeed > 0.0 && !$attacker->isClosed() && $attacker->getWorld() === $world){
			$this->applyWindBurst($attacker, $world, $launchSpeed);
		}
	}

	private static function canPushEntity(Entity $entity, World $world) : bool{
		return !$entity->isClosed() && $entity->isAlive() && !$entity->isFlaggedForDespawn() && $entity->getWorld() === $world &&
			(!$entity instanceof Player || (!$entity->isSpectator() && $world->isPvpAllowed()));
	}

	private function applyWindBurst(Player $attacker, World $world, float $launchSpeed) : void{
		$origin = $attacker->getPosition();
		$world->addParticle($origin, new WindChargeBurstParticle());
		$radius = self::WIND_BURST_RADIUS;
		$bounds = new AxisAlignedBB($origin->x - $radius, $origin->y - $radius, $origin->z - $radius, $origin->x + $radius, $origin->y + $radius, $origin->z + $radius);
		foreach($world->getNearbyEntities($bounds, $attacker) as $nearby){
			if(!self::canPushEntity($nearby, $world)){
				continue;
			}
			$distance = $nearby->getPosition()->distance($origin);
			if($distance >= $radius){
				continue;
			}
			$eye = $nearby->getEyePos();
			if($origin->equals($eye)){
				continue;
			}
			foreach(VoxelRayTrace::betweenPoints($origin, $eye) as $voxel){
				if($world->getBlock($voxel)->calculateIntercept($origin, $eye) !== null){
					continue 2;
				}
			}
			$direction = $eye->subtractVector($origin)->normalize();
			$impulse = $direction->multiply($launchSpeed * (1 - $distance / $radius));
			$nearby->setMotion($nearby->getMotion()->addVector($impulse));
		}
	}

	public function onAttackEntity(Entity $victim, array &$returnedItems) : bool{
		return $this->applyDamage(1);
	}
}
