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

/**
 * A tapered crown on a straight trunk with short lateral branches.
 */
final class PoplarTree extends Tree{

	public function __construct(Block $leafBlock){
		parent::__construct(VanillaBlocks::POPLAR_LOG(), $leafBlock, 9);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 9 + $random->nextBoundedInt(4);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight - 1;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$size = $random->nextBoundedInt(2);
		foreach([1, 2, 3, 3, 3, 2, 1] as $layer => $radius){
			$this->placeLeafDisc($transaction, $x, $y + $this->treeHeight - 6 + $layer, $z, $radius + $size);
		}

		$branchY = $y + $this->treeHeight - 6;
		$facings = Facing::HORIZONTAL;
		$first = $random->nextBoundedInt(4);
		for($b = 0; $b < 2 + $size; ++$b){
			$facing = $facings[($first + $b) % 4];
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$log = VanillaBlocks::POPLAR_LOG()->setAxis(Facing::axis($facing));
			$this->addLog($transaction, $x + $dx, $branchY, $z + $dz, $log);
			if($size !== 0){
				$this->addLog($transaction, $x + $dx, $branchY + 3, $z + $dz, $log);
			}
			$fungusY = $branchY - 1 - $random->nextBoundedInt(2);
			if($transaction->fetchBlockAt($x + $dx, $fungusY, $z + $dz)->getTypeId() === BlockTypeIds::AIR){
				$transaction->addBlockAt($x + $dx, $fungusY, $z + $dz, VanillaBlocks::SHELF_MUSHROOM()->setFacing($facing));
			}
		}
	}
}
