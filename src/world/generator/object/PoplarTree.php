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
use pocketmine\block\BlockTypeIds;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function abs;
use function max;

/**
 * A tapered crown on a straight trunk with short lateral branches.
 */
final class PoplarTree extends Tree{

	public function __construct(Block $leafBlock){
		parent::__construct(VanillaBlocks::POPLAR_LOG(), $leafBlock, 9);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 8 + $random->nextBoundedInt(5);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight - 1;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$branchY = $y + $this->treeHeight - 6;
		$directions = Facing::HORIZONTAL;
		$branches = $random->nextRange(1, 4);
		for($i = 0; $i < $branches; ++$i){
			$j = $random->nextRange($i, 3);
			[$directions[$i], $directions[$j]] = [$directions[$j], $directions[$i]];
			$facing = $directions[$i];
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$this->addLog($transaction, $x + $dx, $branchY, $z + $dz, VanillaBlocks::POPLAR_LOG()->setAxis(Facing::axis($facing)));
		}

		// Alternate the shorter corners along one diagonal for the entire crown.
		$height = $random->nextRange(5, 6);
		$radius = match($random->nextBoundedInt(12)){
			0, 1, 2, 3, 4 => 4,
			5, 6, 7, 8, 9 => 5,
			10 => 6,
			default => 7
		};
		$diagonal = $random->nextBoolean();
		for($layer = -1; $layer < $height; ++$layer){
			$r = match($layer){
				-1, $height - 1 => $radius - 2,
				0, $height - 2, $height - 3 => $radius - 1,
				default => $radius
			};
			$partial = $layer >= $height - 2;
			$limit = $partial ? $r - 1 : $r;
			$yy = $branchY + 1 + $layer;
			for($dx = -$limit; $dx <= $limit; ++$dx){
				for($dz = -$limit; $dz <= $limit; ++$dz){
					$short = $dx * $dz !== 0 && ($dx * $dz > 0) === $diagonal;
					$edge = $r + ($short ? 1 : ($partial ? -1 : 0));
					$distance = abs($dx) + abs($dz);
					if($distance > $edge || ($distance === $edge && $random->nextFloat() < 0.15)){
						continue;
					}
					$this->addLeaf($transaction, $x + $dx, $yy, $z + $dz);
				}
			}
		}

		foreach(Facing::HORIZONTAL as $facing){
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$log = VanillaBlocks::POPLAR_LOG()->setAxis(Facing::axis($facing));
			for($step = 1; $step <= $radius - 4; ++$step){
				$this->addLog($transaction, $x + $dx * $step, $branchY + $height - 3, $z + $dz * $step, $log);
			}
		}

		// Bedrock samples include bare trunks and trunks with one or two fungi.
		for($i = $random->nextRange(0, 2); $i > 0; --$i){
			$facing = $directions[$i - 1];
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$yy = $y + 1 + $random->nextBoundedInt(max(1, $branchY - $y - 1));
			if($transaction->fetchBlockAt($x + $dx, $yy, $z + $dz)->getTypeId() === BlockTypeIds::AIR){
				$fungus = VanillaBlocks::SHELF_MUSHROOM()->setFacing($facing)->setAge($random->nextBoundedInt(2));
				$transaction->addBlockAt($x + $dx, $yy, $z + $dz, $fungus);
			}
		}
	}
}
