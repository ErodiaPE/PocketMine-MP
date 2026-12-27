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

use pocketmine\block\utils\BlockEventHelper;
use pocketmine\world\World;
use function mt_rand;

/**
 * Open at night, closed during the day. Shared by both the open and closed block types.
 */
class Eyeblossom extends Flower{

	public function isOpen() : bool{
		return $this->getTypeId() === BlockTypeIds::OPEN_EYEBLOSSOM;
	}

	public function ticksRandomly() : bool{ return true; }

	public function onRandomTick() : void{
		$this->updateForTime();
	}

	public function onScheduledUpdate() : void{
		$this->updateForTime();
	}

	private function updateForTime() : void{
		$world = $this->position->getWorld();
		$time = $world->getTimeOfDay();
		$night = $time >= World::TIME_NIGHT && $time < World::TIME_SUNRISE;
		if($night === $this->isOpen()){
			return;
		}
		if(!BlockEventHelper::grow($this, $night ? VanillaBlocks::OPEN_EYEBLOSSOM() : VanillaBlocks::CLOSED_EYEBLOSSOM(), null)){
			return;
		}

		//neighbouring eyeblossoms follow shortly after
		for($x = -3; $x <= 3; ++$x){
			for($y = -2; $y <= 2; ++$y){
				for($z = -3; $z <= 3; ++$z){
					$pos = $this->position->add($x, $y, $z);
					$block = $world->getBlock($pos);
					if($block instanceof Eyeblossom && $block->isOpen() !== $night){
						$world->scheduleDelayedBlockUpdate($pos, mt_rand(5, 30));
					}
				}
			}
		}
	}
}
