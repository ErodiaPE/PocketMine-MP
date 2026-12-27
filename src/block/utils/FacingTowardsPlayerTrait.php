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

namespace pocketmine\block\utils;

use pocketmine\block\Block;
use pocketmine\math\Facing;
use pocketmine\player\Player;
use function abs;

trait FacingTowardsPlayerTrait{

	/** Returns the face of the placed block that points towards the player, including up and down when close to it. */
	private function getFacingTowardsPlayer(Block $blockReplace, Player $player) : int{
		$pos = $blockReplace->getPosition();
		$playerPos = $player->getPosition();
		if(abs($playerPos->x - $pos->x) < 2 && abs($playerPos->z - $pos->z) < 2){
			$y = $player->getEyePos()->y;
			if($y - $pos->y > 2){
				return Facing::UP;
			}
			if($pos->y - $y > 0){
				return Facing::DOWN;
			}
		}
		return Facing::opposite($player->getHorizontalFacing());
	}
}
