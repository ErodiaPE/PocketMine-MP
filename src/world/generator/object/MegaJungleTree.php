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

final class MegaJungleTree extends Tree{

	public function __construct(){
		parent::__construct(VanillaBlocks::JUNGLE_LOG(), VanillaBlocks::JUNGLE_LEAVES(), 11);
		$this->trunkWidth = 2;
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 11 + $random->nextBoundedInt(10);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		//side branches between mid-height and the crown
		for($yy = $this->treeHeight - 5 - $random->nextBoundedInt(3); $yy > $this->treeHeight >> 1; $yy -= 3 + $random->nextBoundedInt(3)){
			$facing = Facing::HORIZONTAL[$random->nextBoundedInt(4)];
			[$dx, , $dz] = Facing::OFFSET[$facing];
			$bx = $x + ($dx > 0 ? 1 : 0);
			$bz = $z + ($dz > 0 ? 1 : 0);
			$log = VanillaBlocks::JUNGLE_LOG()->setAxis(Facing::axis($facing));
			for($i = 1; $i <= 2; ++$i){
				$this->addLog($transaction, $bx + $dx * $i, $y + $yy, $bz + $dz * $i, $log);
			}
			$this->placeLeafDisc($transaction, $bx + $dx * 2, $y + $yy, $bz + $dz * 2, 2);
			$this->placeLeafDisc($transaction, $bx + $dx * 2, $y + $yy + 1, $bz + $dz * 2, 1);
		}

		for($i = 0; $i < 3; ++$i){
			$this->placeLeafDisc($transaction, $x, $y + $this->treeHeight - $i, $z, $i + 1, 2);
		}
	}
}
