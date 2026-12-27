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

use pocketmine\block\BlockTypeIds;
use pocketmine\block\MangrovePropagule;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function intdiv;

final class MangroveTree extends Tree{
	private int $rootHeight = 1;

	public function __construct(){
		parent::__construct(VanillaBlocks::MANGROVE_LOG(), VanillaBlocks::MANGROVE_LEAVES(), 6);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->rootHeight = 1 + $random->nextBoundedInt(3);
		$this->treeHeight = $this->rootHeight + 5 + $random->nextBoundedInt(4);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function placeTrunk(int $x, int $y, int $z, Random $random, int $trunkHeight, BlockTransaction $transaction) : void{
		//the trunk stands on its roots, the ground is left untouched
		for($yy = 0; $yy < $this->rootHeight; ++$yy){
			$this->placeRoot($transaction, $x, $y + $yy, $z);
		}
		for($yy = $this->rootHeight; $yy < $trunkHeight; ++$yy){
			$this->addLog($transaction, $x, $y + $yy, $z, $this->trunkBlock);
		}

		foreach(Facing::HORIZONTAL as $facing){
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$rx = $x + $dx;
			$rz = $z + $dz;
			for($yy = $y + $this->rootHeight - 1; $yy >= $y - 3; --$yy){
				if(!$this->placeRoot($transaction, $rx, $yy, $rz)){
					break;
				}
				if($yy === $y + intdiv($this->rootHeight, 2) && $random->nextBoolean()){
					$rx += $dx;
					$rz += $dz;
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
		foreach([-2 => 3, -1 => 3, 0 => 2, 1 => 1] as $yOff => $radius){
			$this->placeLeafDisc($transaction, $x, $top + $yOff, $z, $radius);
		}

		for($xx = $x - 3; $xx <= $x + 3; ++$xx){
			for($zz = $z - 3; $zz <= $z + 3; ++$zz){
				if(
					$transaction->fetchBlockAt($xx, $top - 2, $zz)->getTypeId() === BlockTypeIds::MANGROVE_LEAVES &&
					$transaction->fetchBlockAt($xx, $top - 3, $zz)->getTypeId() === BlockTypeIds::AIR &&
					$random->nextBoundedInt(8) === 0
				){
					$transaction->addBlockAt($xx, $top - 3, $zz, VanillaBlocks::MANGROVE_PROPAGULE()
						->setHanging(true)
						->setStage($random->nextBoundedInt(MangrovePropagule::MAX_STAGE + 1)));
				}
			}
		}
	}
}
