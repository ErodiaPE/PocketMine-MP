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

final class CherryTree extends Tree{

	public function __construct(){
		parent::__construct(VanillaBlocks::CHERRY_LOG(), VanillaBlocks::CHERRY_LEAVES(), 6);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 6 + $random->nextBoundedInt(3);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function getClearanceRadius(int $height) : int{
		return $height < 2 ? 0 : 2;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$direction = $random->nextBoundedInt(4);
		$branches = 1 + $random->nextBoundedInt(3);
		for($branch = 0; $branch < $branches; ++$branch){
			$facing = Facing::HORIZONTAL[($direction + $branch) % 4];
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$log = VanillaBlocks::CHERRY_LOG()->setAxis(Facing::axis($facing));
			$by = $y + $this->treeHeight - 3 - $random->nextBoundedInt(2);
			$length = 2 + $random->nextBoundedInt(3);
			for($i = 1; $i <= $length; ++$i){
				$this->addLog($transaction, $x + $dx * $i, $by + ($i >> 1), $z + $dz * $i, $log);
			}
			$tipX = $x + $dx * $length;
			$tipZ = $z + $dz * $length;
			$tipY = $by + ($length >> 1);
			$branchTop = $y + $this->treeHeight - $random->nextBoundedInt(2);
			for($yy = $tipY + 1; $yy <= $branchTop; ++$yy){
				$this->addLog($transaction, $tipX, $yy, $tipZ, $this->trunkBlock);
			}
			$this->placeBlossom($transaction, $tipX, $branchTop, $tipZ, $random);
		}
	}

	private function placeBlossom(BlockTransaction $transaction, int $x, int $y, int $z, Random $random) : void{
		foreach([-2 => 2, -1 => 3, 0 => 3, 1 => 2, 2 => 1] as $yOff => $radius){
			$this->placeLeafDisc($transaction, $x, $y + $yOff, $z, $radius);
		}
		for($i = 0; $i < 5; ++$i){
			$xx = $x + $random->nextRange(-3, 3);
			$zz = $z + $random->nextRange(-3, 3);
			if($transaction->fetchBlockAt($xx, $y - 1, $zz)->getTypeId() === $this->leafBlock->getTypeId()){
				$this->placeLeafDisc($transaction, $xx, $y - 3, $zz, 0);
			}
		}
	}
}
