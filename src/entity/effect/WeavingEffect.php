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

use pocketmine\block\BlockTypeIds;
use pocketmine\block\utils\BlockEventHelper;
use pocketmine\block\utils\SupportType;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\world\format\Chunk;
use pocketmine\world\Position;
use function mt_rand;
use function shuffle;

final class WeavingEffect extends Effect{

	/** @internal */
	public function onDeath(Position $position) : void{
		$world = $position->getWorld();
		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();
		$candidates = [];
		for($dx = -1; $dx <= 1; ++$dx){
			for($dz = -1; $dz <= 1; ++$dz){
				for($dy = -1; $dy <= 1; ++$dy){
					$candidates[] = [$x + $dx, $y + $dy, $z + $dz];
				}
			}
		}

		shuffle($candidates);
		$remaining = mt_rand(2, 3);
		foreach($candidates as [$x, $y, $z]){
			if(!$world->isInWorld($x, $y, $z) || !$world->isChunkLoaded($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)){
				continue;
			}
			$target = $world->getBlockAt($x, $y, $z);
			$support = $world->getBlockAt($x, $y - 1, $z);
			if($target->getTypeId() === BlockTypeIds::AIR && $support->getSupportType(Facing::UP) === SupportType::FULL &&
				BlockEventHelper::form($target, VanillaBlocks::COBWEB(), $support) && --$remaining === 0){
				break;
			}
		}
	}
}
