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

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$this->placeBlossom($transaction, $x, $y + $this->treeHeight - 1, $z);

		//one branch on each side of the trunk
		$first = Facing::HORIZONTAL[$random->nextBoundedInt(4)];
		foreach([$first, Facing::opposite($first)] as $facing){
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$log = VanillaBlocks::CHERRY_LOG()->setAxis(Facing::axis($facing));
			$by = $y + $this->treeHeight - 3 - $random->nextBoundedInt(2);
			$length = 2 + $random->nextBoundedInt(2);
			for($i = 1; $i <= $length; ++$i){
				$this->addLog($transaction, $x + $dx * $i, $by, $z + $dz * $i, $log);
			}
			$tipX = $x + $dx * $length;
			$tipZ = $z + $dz * $length;
			for($i = 1; $i <= 2; ++$i){
				$this->addLog($transaction, $tipX, $by + $i, $tipZ, $this->trunkBlock);
			}
			$this->placeBlossom($transaction, $tipX, $by + 2, $tipZ);
		}
	}

	private function placeBlossom(BlockTransaction $transaction, int $x, int $y, int $z) : void{
		foreach([-1 => 2, 0 => 3, 1 => 2, 2 => 1] as $yOff => $radius){
			$this->placeLeafDisc($transaction, $x, $y + $yOff, $z, $radius);
		}
	}
}
