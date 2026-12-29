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
use pocketmine\block\Leaves;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Wood;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;

final class MegaJungleTree extends Tree{

	public function __construct(){
		parent::__construct(VanillaBlocks::JUNGLE_LOG(), VanillaBlocks::JUNGLE_LEAVES(), 11);
		$this->trunkWidth = 2;
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 10 + $random->nextBoundedInt(3) + $random->nextBoundedInt(20);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	public function canPlaceObject(ChunkManager $world, int $x, int $y, int $z, Random $random) : bool{
		for($dx = -1; $dx <= 1; ++$dx){
			for($dz = -1; $dz <= 1; ++$dz){
				if($dx >= 0 && $dz >= 0){
					continue;
				}
				$block = $world->getBlockAt($x + $dx, $y, $z + $dz);
				if($block->getTypeId() !== BlockTypeIds::AIR && !$block instanceof Wood && !$block instanceof Leaves){
					return false;
				}
			}
		}
		return parent::canPlaceObject($world, $x, $y, $z, $random);
	}

	protected function getClearanceRadius(int $height) : int{
		return $height === 0 ? 0 : 2;
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		//side branches between mid-height and the crown
		for($yy = $this->treeHeight - 3 - $random->nextBoundedInt(3); $yy > ($this->treeHeight >> 1); $yy -= 2 + $random->nextBoundedInt(5)){
			$facing = Facing::HORIZONTAL[$random->nextBoundedInt(4)];
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$bx = $x + ($dx > 0 ? 1 : 0);
			$bz = $z + ($dz > 0 ? 1 : 0);
			$log = VanillaBlocks::JUNGLE_LOG()->setAxis(Facing::axis($facing));
			for($i = 1; $i <= 5; ++$i){
				$this->addLog($transaction, $bx + $dx * $i, $y + $yy + ($i >> 1), $bz + $dz * $i, $log);
			}
			$this->placeLeafDisc($transaction, $bx + $dx * 5, $y + $yy + 2, $bz + $dz * 5, 2);
			$this->placeLeafDisc($transaction, $bx + $dx * 5, $y + $yy + 3, $bz + $dz * 5, 1);
		}

		foreach([3, 3, 4] as $depth => $radius){
			$this->placeLeafDisc($transaction, $x, $y + $this->treeHeight - $depth, $z, $radius, 2);
		}

		$this->placeTrunkVines($transaction, $x, $y, $z, $this->treeHeight, $random, 3);
	}
}
