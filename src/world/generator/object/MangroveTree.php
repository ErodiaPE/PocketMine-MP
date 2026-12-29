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
use pocketmine\block\MangrovePropagule;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;

final class MangroveTree extends Tree{
	private int $rootHeight = 1;
	private bool $anchored = false;

	public function __construct(private readonly bool $tall = true){
		parent::__construct(VanillaBlocks::MANGROVE_LOG(), VanillaBlocks::MANGROVE_LEAVES(), 6);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->rootHeight = $this->tall ? $random->nextRange(5, 7) : $random->nextRange(1, 3);
		$this->treeHeight = $this->rootHeight + ($this->tall ? $random->nextRange(5, 13) : $random->nextRange(4, 7));
		$transaction = parent::getBlockTransaction($world, $x, $y, $z, $random);
		return $this->anchored ? $transaction : null;
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function canGrowOn(Block $block) : bool{
		return parent::canGrowOn($block) || $block->getTypeId() === BlockTypeIds::CLAY;
	}

	protected function canOverride(Block $block) : bool{
		return $block instanceof Water || parent::canOverride($block);
	}

	protected function getClearanceRadius(int $height) : int{
		return $height < $this->rootHeight ? 0 : 1;
	}

	protected function placeTrunk(int $x, int $y, int $z, Random $random, int $trunkHeight, BlockTransaction $transaction) : void{
		// Only the roots actually placed in this transaction can anchor the trunk.
		$this->anchored = false;
		$transaction->addBlockAt($x, $y, $z, VanillaBlocks::AIR());
		$this->placeRoot($transaction, $x, $y + $this->rootHeight - 1, $z);
		for($yy = $this->rootHeight; $yy < $trunkHeight; ++$yy){
			$this->addLog($transaction, $x, $y + $yy, $z, $this->trunkBlock);
		}

		foreach(Facing::HORIZONTAL as $facing){
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$length = $this->tall ? $random->nextRange(3, 5) : $random->nextRange(2, 4);
			$rootY = $y + $this->rootHeight - 1;
			for($step = 1; $step <= $length; ++$step){
				$rx = $x + $dx * $step;
				$rz = $z + $dz * $step;
				if(!$this->placeRoot($transaction, $rx, $rootY, $rz)){
					break;
				}
				if(($this->tall && $step === 2) || $step === $length){
					for($yy = $rootY - 1; $yy >= $y - 2; --$yy){
						if(!$this->placeRoot($transaction, $rx, $yy, $rz)){
							if($transaction->fetchBlockAt($rx, $yy, $rz)->isSolid()){
								$this->anchored = true;
							}
							break;
						}
					}
				}
				if($transaction->fetchBlockAt($rx, $rootY + 1, $rz)->getTypeId() === BlockTypeIds::AIR && $random->nextBoolean()){
					$transaction->addBlockAt($rx, $rootY + 1, $rz, VanillaBlocks::MOSS_CARPET());
				}
				if($step > 1 && $rootY > $y){
					--$rootY;
				}
			}
		}
	}

	/**
	 * @return bool whether the root can keep growing downwards
	 */
	private function placeRoot(BlockTransaction $transaction, int $x, int $y, int $z) : bool{
		$existing = $transaction->fetchBlockAt($x, $y, $z);
		if($this->canOverride($existing)){
			$transaction->addBlockAt($x, $y, $z, VanillaBlocks::MANGROVE_ROOTS());
			return true;
		}
		if($existing->getTypeId() === BlockTypeIds::MUD){
			$transaction->addBlockAt($x, $y, $z, VanillaBlocks::MUDDY_MANGROVE_ROOTS());
		}
		return false;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		if(!$this->anchored){
			return;
		}
		$top = $y + $this->treeHeight;
		$direction = $random->nextBoundedInt(4);
		$attachments = [[$x, $top, $z]];
		for($by = $y + $this->rootHeight + 1; $by < $top; ++$by){
			if(!$random->nextBoolean()){
				continue;
			}
			$facing = Facing::HORIZONTAL[$direction];
			$direction = ($direction + $random->nextRange(1, 3)) % 4;
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$length = $random->nextRange(1, $this->tall ? 4 : 3);
			$log = VanillaBlocks::MANGROVE_LOG()->setAxis(Facing::axis($facing));
			for($step = 1; $step <= $length; ++$step){
				$bx = $x + $dx * $step;
				$bz = $z + $dz * $step;
				$this->addLog($transaction, $bx, $by + $step - 1, $bz, $log);
				$attachments[] = [$bx, $by + $step - 1, $bz];
			}
			$attachments[] = [$x + $dx * $length, $by + $length, $z + $dz * $length];
			++$by;
		}
		foreach($attachments as [$cx, $cy, $cz]){
			for($attempt = 0; $attempt < 70; ++$attempt){
				$xx = $cx + $random->nextBoundedInt(3) - $random->nextBoundedInt(3);
				$yy = $cy + $random->nextBoundedInt(2) - $random->nextBoundedInt(2);
				$zz = $cz + $random->nextBoundedInt(3) - $random->nextBoundedInt(3);
				if($transaction->fetchBlockAt($xx, $yy, $zz)->getTypeId() === BlockTypeIds::AIR){
					$this->addLeaf($transaction, $xx, $yy, $zz);
				}
			}
		}

		$propagules = [];

		foreach($transaction->getBlocks() as [$xx, $yy, $zz, $block]){
			if($block->getTypeId() !== BlockTypeIds::MANGROVE_LEAVES){
				continue;
			}
			if(!isset($propagules[$xx][$yy][$zz]) && $random->nextFloat() < 0.14 &&
				$transaction->fetchBlockAt($xx, $yy - 1, $zz)->getTypeId() === BlockTypeIds::AIR &&
				$transaction->fetchBlockAt($xx, $yy - 2, $zz)->getTypeId() === BlockTypeIds::AIR){
				for($dx = -1; $dx <= 1; ++$dx){
					for($dz = -1; $dz <= 1; ++$dz){
						$propagules[$xx + $dx][$yy][$zz + $dz] = true;
					}
				}
				$transaction->addBlockAt($xx, $yy - 1, $zz, VanillaBlocks::MANGROVE_PROPAGULE()
					->setHanging(true)
					->setStage($random->nextBoundedInt(MangrovePropagule::MAX_STAGE + 1)));
			}
			foreach(Facing::HORIZONTAL as $facing){
				[$dx, , $dz] = Facing::OFFSET[$facing];
				$vx = $xx + $dx;
				$vz = $zz + $dz;
				if($transaction->fetchBlockAt($vx, $yy, $vz)->getTypeId() !== BlockTypeIds::AIR || $random->nextFloat() >= 0.125){
					continue;
				}
				$vine = VanillaBlocks::VINES()->setFace(Facing::opposite($facing), true);
				$length = 5;
				for($offset = 0; $offset < $length && $yy - $offset >= $y; ++$offset){
					if($transaction->fetchBlockAt($vx, $yy - $offset, $vz)->getTypeId() !== BlockTypeIds::AIR){
						break;
					}
					$transaction->addBlockAt($vx, $yy - $offset, $vz, $vine);
				}
			}
		}
	}
}
