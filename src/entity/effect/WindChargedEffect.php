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

namespace pocketmine\entity\effect;

use pocketmine\entity\Attribute;
use pocketmine\entity\Living;
use pocketmine\math\AxisAlignedBB;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\network\mcpe\protocol\types\ParticleIds;
use pocketmine\world\Position;
use function sqrt;

final class WindChargedEffect extends Effect{
	private const BURST_RADIUS = 3.0;

	/** @internal */
	public function onDeath(Living $entity, Position $position) : void{
		$world = $position->getWorld();
		$center = $position->add(0, $entity->getSize()->getHeight() / 2, 0);
		$world->broadcastPacketToViewers($center, LevelEventPacket::standardParticle(ParticleIds::WIND_EXPLOSION, 0, $center));
		$world->broadcastPacketToViewers($center, LevelSoundEventPacket::nonActorSound(LevelSoundEvent::WIND_CHARGE_BURST, $center, false));

		$bounds = (new AxisAlignedBB($center->x, $center->y, $center->z, $center->x, $center->y, $center->z))
			->expandedCopy(self::BURST_RADIUS, self::BURST_RADIUS, self::BURST_RADIUS);
		foreach($world->getNearbyEntities($bounds, $entity) as $nearby){
			if(!$nearby instanceof Living || !$nearby->isAlive()){
				continue;
			}

			$offset = $nearby->getPosition()->add(0, $nearby->getSize()->getHeight() / 2, 0)->subtractVector($center);
			$distance = $offset->length();
			if($distance >= self::BURST_RADIUS){
				continue;
			}
			$resistance = $nearby->getAttributeMap()->get(Attribute::KNOCKBACK_RESISTANCE)?->getValue() ?? 0;
			$force = (1 - $distance / self::BURST_RADIUS) * (1 - $resistance);
			if($force <= 0){
				continue;
			}

			$horizontal = sqrt($offset->x ** 2 + $offset->z ** 2);
			$scale = $horizontal > 0 ? $force / $horizontal : 0;
			$nearby->setMotion($nearby->getMotion()->add($offset->x * $scale, $force * 0.6, $offset->z * $scale));
		}
	}
}
