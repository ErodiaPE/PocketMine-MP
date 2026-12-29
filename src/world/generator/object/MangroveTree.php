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

	public function __construct(){
		parent::__construct(VanillaBlocks::MANGROVE_LOG(), VanillaBlocks::MANGROVE_LEAVES(), 6);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->rootHeight = 5 + $random->nextBoundedInt(3);
		$this->treeHeight = $this->rootHeight + 8 + $random->nextBoundedInt(6);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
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

	public function canPlaceObject(ChunkManager $world, int $x, int $y, int $z, Random $random) : bool{
		if(!parent::canPlaceObject($world, $x, $y, $z, $random)){
			return false;
		}
		foreach(Facing::HORIZONTAL as $facing){
			[$dx, , $dz] = Facing::OFFSET[$facing];
			for($step = 2; $step <= 5; ++$step){
				for($yy = $y; $yy >= $y - 2; --$yy){
					if($world->getBlockAt($x + $dx * $step, $yy, $z + $dz * $step)->isSolid()){
						return true;
					}
				}
			}
		}
		return false;
	}

	protected function placeTrunk(int $x, int $y, int $z, Random $random, int $trunkHeight, BlockTransaction $transaction) : void{
		//the trunk stands on its roots, the ground is left untouched
		$transaction->addBlockAt($x, $y, $z, VanillaBlocks::AIR());
		$this->placeRoot($transaction, $x, $y + $this->rootHeight - 1, $z);
		for($yy = $this->rootHeight; $yy < $trunkHeight; ++$yy){
			$this->addLog($transaction, $x, $y + $yy, $z, $this->trunkBlock);
		}

		foreach(Facing::HORIZONTAL as $facing){
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$length = 3 + $random->nextBoundedInt(3);
			$rootY = $y + $this->rootHeight - 1;
			for($step = 1; $step <= $length; ++$step){
				$rx = $x + $dx * $step;
				$rz = $z + $dz * $step;
				if(!$this->placeRoot($transaction, $rx, $rootY, $rz)){
					break;
				}
				if($step === 2 || $step === $length){
					for($yy = $rootY - 1; $yy >= $y - 2; --$yy){
						if(!$this->placeRoot($transaction, $rx, $yy, $rz)){
							break;
						}
					}
				}
				if($transaction->fetchBlockAt($rx, $rootY + 1, $rz)->getTypeId() === BlockTypeIds::AIR && $random->nextBoundedInt(4) === 0){
					$transaction->addBlockAt($rx, $rootY + 1, $rz, VanillaBlocks::MOSS_CARPET());
				}
				if($step > 1){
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
		$top = $y + $this->treeHeight;
		$direction = $random->nextBoundedInt(4);
		for($branch = 0; $branch < 3; ++$branch){
			$facing = Facing::HORIZONTAL[($direction + $branch) % 4];
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$by = $y + $this->rootHeight + 2 + $branch * 2;
			$length = 2 + $random->nextBoundedInt(2);
			$log = VanillaBlocks::MANGROVE_LOG()->setAxis(Facing::axis($facing));
			for($step = 1; $step <= $length; ++$step){
				$this->addLog($transaction, $x + $dx * $step, $by + $step - 1, $z + $dz * $step, $log);
			}
			$this->placeCrown($transaction, $x + $dx * $length, $by + $length, $z + $dz * $length);
		}
		$this->placeCrown($transaction, $x, $top, $z);

		foreach($transaction->getBlocks() as [$xx, $yy, $zz, $block]){
			if($block->getTypeId() !== BlockTypeIds::MANGROVE_LEAVES){
				continue;
			}
			if($transaction->fetchBlockAt($xx, $yy - 1, $zz)->getTypeId() === BlockTypeIds::AIR && $random->nextBoundedInt(18) === 0){
				$transaction->addBlockAt($xx, $yy - 1, $zz, VanillaBlocks::MANGROVE_PROPAGULE()
					->setHanging(true)
					->setStage($random->nextBoundedInt(MangrovePropagule::MAX_STAGE + 1)));
			}
			foreach(Facing::HORIZONTAL as $facing){
				[$dx, , $dz] = Facing::OFFSET[$facing];
				$vx = $xx + $dx;
				$vz = $zz + $dz;
				if($transaction->fetchBlockAt($vx, $yy, $vz)->getTypeId() !== BlockTypeIds::AIR || $random->nextBoundedInt(3) !== 0){
					continue;
				}
				$vine = VanillaBlocks::VINES()->setFace(Facing::opposite($facing), true);
				$length = 2 + $random->nextBoundedInt(6);
				for($offset = 0; $offset < $length && $yy - $offset >= $y; ++$offset){
					if($transaction->fetchBlockAt($vx, $yy - $offset, $vz)->getTypeId() !== BlockTypeIds::AIR){
						break;
					}
					$transaction->addBlockAt($vx, $yy - $offset, $vz, $vine);
				}
			}
		}
	}

	private function placeCrown(BlockTransaction $transaction, int $x, int $y, int $z) : void{
		foreach([-2 => 2, -1 => 3, 0 => 3, 1 => 2, 2 => 1] as $offset => $radius){
			$this->placeLeafDisc($transaction, $x, $y + $offset, $z, $radius);
		}
	}
}
