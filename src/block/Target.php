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

use pocketmine\block\utils\AnalogRedstoneSignalEmitter;
use pocketmine\block\utils\AnalogRedstoneSignalEmitterTrait;
use pocketmine\entity\projectile\Arrow;
use pocketmine\entity\projectile\Projectile;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use function abs;
use function ceil;
use function max;

class Target extends Opaque implements AnalogRedstoneSignalEmitter{
	use AnalogRedstoneSignalEmitterTrait;

	/** @param Vector3 $hit Hit position relative to the block origin. */
	public static function getHitStrength(Vector3 $hit, int $face) : int{
		$x = abs($hit->x - 0.5);
		$y = abs($hit->y - 0.5);
		$z = abs($hit->z - 0.5);
		$radius = match(Facing::axis($face)){
			Axis::X => max($y, $z),
			Axis::Y => max($x, $z),
			Axis::Z => max($x, $y),
			default => throw new \InvalidArgumentException("Invalid target face $face")
		};
		return max(1, (int) ceil(15 * (1 - 2 * $radius)));
	}

	public function onProjectileHit(Projectile $projectile, RayTraceResult $hitResult) : void{
		if($this->signalStrength !== 0){
			return;
		}
		$world = $this->position->getWorld();
		$this->signalStrength = self::getHitStrength($hitResult->getHitVector()->subtractVector($this->position), $hitResult->getHitFace());
		$world->setBlock($this->position, $this);
		$world->scheduleDelayedBlockUpdate($this->position, $projectile instanceof Arrow ? 20 : 8);
	}

	public function onScheduledUpdate() : void{
		if($this->signalStrength !== 0){
			$this->position->getWorld()->setBlock($this->position, $this->setOutputSignalStrength(0));
		}
	}

	public function getFlameEncouragement() : int{
		return 15;
	}

	public function getFlammability() : int{
		return 20;
	}
}
