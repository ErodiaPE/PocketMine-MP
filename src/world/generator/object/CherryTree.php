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

use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function abs;

final class CherryTree extends Tree{
	private int $branches = 1;

	public function __construct(){
		parent::__construct(VanillaBlocks::CHERRY_LOG(), VanillaBlocks::CHERRY_LEAVES(), 6);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 6 + $random->nextBoundedInt(3);
		$this->branches = $random->nextRange(1, 3);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight - ($this->branches === 1 ? 2 : 0);
	}

	protected function getClearanceRadius(int $height) : int{
		return $height < 2 ? 0 : 2;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$direction = $random->nextBoundedInt(4);
		$first = Facing::HORIZONTAL[$direction];
		$directions = [$first, Facing::opposite($first), Facing::rotateY($first, $random->nextBoolean())];
		for($branch = 0; $branch < $this->branches; ++$branch){
			$facing = $directions[$branch];
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$log = VanillaBlocks::CHERRY_LOG()->setAxis(Facing::axis($facing));
			$by = $y + $this->treeHeight - 3 - ($this->branches === 1 ? 0 : $random->nextBoundedInt(2));
			$length = 2 + $random->nextBoundedInt(3);
			$bend = $random->nextRange(1, $length);
			for($i = 1; $i <= $length; ++$i){
				$this->addLog($transaction, $x + $dx * $i, $by + ($i > $bend ? 1 : 0), $z + $dz * $i, $log);
			}
			$tipX = $x + $dx * $length;
			$tipZ = $z + $dz * $length;
			$tipY = $by + ($length > $bend ? 1 : 0);
			$branchTop = $y + $this->treeHeight - $random->nextBoundedInt(2);
			for($yy = $tipY + 1; $yy <= $branchTop; ++$yy){
				$this->addLog($transaction, $tipX, $yy, $tipZ, $this->trunkBlock);
			}
			$this->placeBlossom($transaction, $tipX, $branchTop, $tipZ, $random);
		}
	}

	private function placeBlossom(BlockTransaction $transaction, int $x, int $y, int $z, Random $random) : void{
		// Five layers around each branch, with isolated pendants below the rim.
		foreach([-2 => 3, -1 => 3, 0 => 3, 1 => 2, 2 => 1] as $dy => $radius){
			for($dx = -$radius; $dx <= $radius; ++$dx){
				for($dz = -$radius; $dz <= $radius; ++$dz){
					$edge = abs($dx) === $radius || abs($dz) === $radius;
					$corner = abs($dx) === $radius && abs($dz) === $radius;
					if(($corner && ($dy === 1 || $random->nextBoundedInt(3) !== 0)) ||
						($edge && $dy < 0 && $random->nextFloat() < ($dy === -2 ? 0.8 : 0.4))){
						continue;
					}
					$this->addLeaf($transaction, $x + $dx, $y + $dy, $z + $dz);
					if($dy === -2 && abs($dx) + abs($dz) >= 2 && $random->nextBoundedInt(5) === 0 &&
						$transaction->fetchBlockAt($x + $dx, $y - 2, $z + $dz)->hasSameTypeId($this->leafBlock)){
						$this->addLeaf($transaction, $x + $dx, $y - 3, $z + $dz);
					}
				}
			}
		}
	}
}
