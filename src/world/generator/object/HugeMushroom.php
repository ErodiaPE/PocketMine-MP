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

namespace pocketmine\world\generator\object;

use pocketmine\block\Block;
use pocketmine\block\BlockTypeTags;
use pocketmine\block\Leaves;
use pocketmine\block\RedMushroom;
use pocketmine\block\RedMushroomBlock;
use pocketmine\block\utils\MushroomBlockType;
use pocketmine\block\VanillaBlocks;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function abs;

final class HugeMushroom{

	public function __construct(
		private readonly RedMushroomBlock $capBlock,
		private readonly bool $red
	){}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$height = 4 + $random->nextBoundedInt(3);
		if($random->nextBoundedInt(12) === 0){
			$height *= 2;
		}

		if(!$world->isInWorld($x, $y - 1, $z) || !$world->isInWorld($x, $y + $height + 1, $z)){
			return null;
		}

		$ground = $world->getBlockAt($x, $y - 1, $z);
		if(!$ground->hasTypeTag(BlockTypeTags::DIRT) && !$ground->hasTypeTag(BlockTypeTags::MUD) && !$ground->hasTypeTag(BlockTypeTags::NYLIUM)){
			return null;
		}

		//check clearance: 1x1 column below the cap, wider cap area from capStart upwards
		$capStart = $this->red ? $height - 3 : $height;
		for($yy = 0; $yy <= $height; ++$yy){
			$radius = $yy < $capStart ? 0 : ($this->red ? 2 : 3);
			for($dx = -$radius; $dx <= $radius; ++$dx){
				for($dz = -$radius; $dz <= $radius; ++$dz){
					if(!$this->canOverride($world->getBlockAt($x + $dx, $y + $yy, $z + $dz))){
						return null;
					}
				}
			}
		}

		$tx = new BlockTransaction($world);
		$stem = VanillaBlocks::MUSHROOM_STEM();
		for($yy = 0; $yy < $height; ++$yy){
			$tx->addBlockAt($x, $y + $yy, $z, $stem);
		}

		if($this->red){
			$this->placeRedCap($tx, $x, $y + $height, $z);
		}else{
			$this->placeBrownCap($tx, $x, $y + $height, $z);
		}

		return $tx;
	}

	private function placeBrownCap(BlockTransaction $tx, int $x, int $topY, int $z) : void{
		for($dx = -3; $dx <= 3; ++$dx){
			for($dz = -3; $dz <= 3; ++$dz){
				if(abs($dx) === 3 && abs($dz) === 3){
					continue;
				}
				$type = self::capType(
					$dx === -3 || ($dx === -2 && abs($dz) === 3),
					$dx === 3 || ($dx === 2 && abs($dz) === 3),
					$dz === -3 || ($dz === -2 && abs($dx) === 3),
					$dz === 3 || ($dz === 2 && abs($dx) === 3),
				);
				$tx->addBlockAt($x + $dx, $topY, $z + $dz, (clone $this->capBlock)->setMushroomBlockType($type));
			}
		}
	}

	private function placeRedCap(BlockTransaction $tx, int $x, int $topY, int $z) : void{
		for($dx = -1; $dx <= 1; ++$dx){
			for($dz = -1; $dz <= 1; ++$dz){
				$type = self::capType($dx === -1, $dx === 1, $dz === -1, $dz === 1);
				$tx->addBlockAt($x + $dx, $topY, $z + $dz, (clone $this->capBlock)->setMushroomBlockType($type));
			}
		}
		for($yy = $topY - 3; $yy < $topY; ++$yy){
			for($dx = -2; $dx <= 2; ++$dx){
				for($dz = -2; $dz <= 2; ++$dz){
					if((abs($dx) !== 2 && abs($dz) !== 2) || (abs($dx) === 2 && abs($dz) === 2)){
						continue;
					}
					$type = self::capType($dx < 0, $dx > 0, $dz < 0, $dz > 0);
					$tx->addBlockAt($x + $dx, $yy, $z + $dz, (clone $this->capBlock)->setMushroomBlockType($type));
				}
			}
		}
	}

	private static function capType(bool $west, bool $east, bool $north, bool $south) : MushroomBlockType{
		return match(true){
			$north && $west => MushroomBlockType::CAP_NORTHWEST,
			$north && $east => MushroomBlockType::CAP_NORTHEAST,
			$north => MushroomBlockType::CAP_NORTH,
			$south && $west => MushroomBlockType::CAP_SOUTHWEST,
			$south && $east => MushroomBlockType::CAP_SOUTHEAST,
			$south => MushroomBlockType::CAP_SOUTH,
			$west => MushroomBlockType::CAP_WEST,
			$east => MushroomBlockType::CAP_EAST,
			default => MushroomBlockType::CAP_MIDDLE,
		};
	}

	private function canOverride(Block $block) : bool{
		return $block->canBeReplaced() || $block instanceof Leaves || $block instanceof RedMushroom;
	}
}
