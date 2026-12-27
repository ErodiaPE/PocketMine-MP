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
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function abs;
use function mt_rand;

/**
 * Moss block and pale moss block.
 */
class MossBlock extends Opaque{

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if(!$item instanceof Fertilizer || $this->getSide(Facing::UP)->getTypeId() !== BlockTypeIds::AIR){
			return false;
		}
		$item->pop();

		$world = $this->position->getWorld();
		$radiusX = mt_rand(2, 3);
		$radiusZ = mt_rand(2, 3);
		for($dx = -$radiusX; $dx <= $radiusX; ++$dx){
			for($dz = -$radiusZ; $dz <= $radiusZ; ++$dz){
				$edgeX = abs($dx) === $radiusX;
				$edgeZ = abs($dz) === $radiusZ;
				//corners are never converted, edges only most of the time
				if(($edgeX && $edgeZ) || (($edgeX || $edgeZ) && mt_rand(1, 4) === 1)){
					continue;
				}
				$x = $this->position->getFloorX() + $dx;
				$z = $this->position->getFloorZ() + $dz;
				for($y = $this->position->getFloorY() + 5; $y >= $this->position->getFloorY() - 5; --$y){
					if(!$world->isInWorld($x, $y, $z) || !$world->isInWorld($x, $y + 1, $z)){
						continue;
					}
					$ground = $world->getBlockAt($x, $y, $z);
					if(($ground->getTypeId() === $this->getTypeId() || $this->isReplaceableByMoss($ground)) && $world->getBlockAt($x, $y + 1, $z)->getTypeId() === BlockTypeIds::AIR){
						if($ground->getTypeId() === $this->getTypeId() || BlockEventHelper::spread($ground, clone $this, $this)){
							$this->growVegetation($world->getBlockAt($x, $y + 1, $z));
						}
						break;
					}
				}
			}
		}

		return true;
	}

	private function isReplaceableByMoss(Block $block) : bool{
		return match($block->getTypeId()){
			BlockTypeIds::STONE,
			BlockTypeIds::GRANITE,
			BlockTypeIds::DIORITE,
			BlockTypeIds::ANDESITE,
			BlockTypeIds::TUFF,
			BlockTypeIds::DEEPSLATE,
			BlockTypeIds::DIRT,
			BlockTypeIds::GRASS,
			BlockTypeIds::PODZOL,
			BlockTypeIds::MYCELIUM,
			BlockTypeIds::MUD => true,
			default => false
		};
	}

	private function growVegetation(Block $air) : void{
		$pale = $this->getTypeId() === BlockTypeIds::PALE_MOSS_BLOCK;
		if(mt_rand(1, 10) > ($pale ? 3 : 6)){
			return;
		}
		$roll = mt_rand(1, $pale ? 60 : 96);
		if($pale){
			if($roll <= 25){
				[$base, $upper] = VanillaBlocks::PALE_MOSS_CARPET()->createParts($air);
				if(BlockEventHelper::spread($air, $base, $this) && $upper !== null){
					BlockEventHelper::spread($air->getSide(Facing::UP), $upper, $this);
				}
				return;
			}
			$tall = $roll > 50;
		}else{
			$plant = match(true){
				$roll <= 4 => VanillaBlocks::FLOWERING_AZALEA(),
				$roll <= 11 => VanillaBlocks::AZALEA(),
				$roll <= 36 => VanillaBlocks::MOSS_CARPET(),
				default => null
			};
			if($plant !== null){
				BlockEventHelper::spread($air, $plant, $this);
				return;
			}
			$tall = $roll > 86;
		}

		if(!$tall){
			BlockEventHelper::spread($air, VanillaBlocks::TALL_GRASS(), $this);
			return;
		}
		$above = $air->getSide(Facing::UP);
		$pos = $above->getPosition();
		if($above->getTypeId() === BlockTypeIds::AIR && $pos->getWorld()->isInWorld($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())){
			if(BlockEventHelper::spread($air, VanillaBlocks::DOUBLE_TALLGRASS()->setTop(false), $this)){
				BlockEventHelper::spread($above, VanillaBlocks::DOUBLE_TALLGRASS()->setTop(true), $this);
			}
		}
	}

	public function getFlameEncouragement() : int{
		return $this->getTypeId() === BlockTypeIds::PALE_MOSS_BLOCK ? 15 : 0;
	}

	public function getFlammability() : int{
		return $this->getTypeId() === BlockTypeIds::PALE_MOSS_BLOCK ? 100 : 0;
	}
}
