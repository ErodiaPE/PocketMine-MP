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
use pocketmine\block\utils\BlockEventHelper;
use pocketmine\entity\Entity;

/**
 * Ice which cracks a bit more each time something drops onto it, then gives way.
 * TODO: vanilla cracking rules are unverified
 */
class BrittleIce extends Ice implements Ageable{
	use AgeableTrait;

	public const MAX_AGE = 3;

	public function onEntityLand(Entity $entity) : ?float{
		if($entity->getFallDistance() >= 0.5){
			if($this->age >= self::MAX_AGE){
				BlockEventHelper::melt($this, VanillaBlocks::AIR());
			}else{
				$this->age++;
				$this->position->getWorld()->setBlock($this->position, $this);
			}
		}
		return null;
	}
}
