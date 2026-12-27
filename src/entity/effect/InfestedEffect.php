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

use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\Silverfish;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use function mt_rand;

final class InfestedEffect extends Effect{

	/** @internal */
	public function onHurt(Living $entity) : void{
		if($entity::getNetworkTypeId() === EntityIds::SILVERFISH || mt_rand(1, 10) !== 1){
			return;
		}

		$location = $entity->getLocation();
		$position = Location::fromObject($location->add(0, $entity->getSize()->getHeight() / 2, 0), $location->getWorld(), $location->yaw);
		$count = mt_rand(1, 2);
		for($i = 0; $i < $count; ++$i){
			$mob = new Silverfish($position);
			$mob->setMotion($entity->getDirectionVector()->multiply(0.3)->add(0, 0.2, 0));
			$mob->spawnToAll();
		}
	}
}
