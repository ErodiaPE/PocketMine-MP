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
use pocketmine\math\Axis;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function abs;
use function cos;
use function round;
use function sin;
use const M_PI;

final class MegaJungleTree extends Tree{

	public function __construct(){
		parent::__construct(VanillaBlocks::JUNGLE_LOG(), VanillaBlocks::JUNGLE_LEAVES(), 11);
		$this->trunkWidth = 2;
		$this->taperedTrunk = true;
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
		for($yy = $this->treeHeight - 2 - $random->nextBoundedInt(4); $yy > ($this->treeHeight >> 1); $yy -= 2 + $random->nextBoundedInt(4)){
			$angle = 2 * M_PI * $random->nextFloat();
			$dx = cos($angle);
			$dz = sin($angle);
			$log = VanillaBlocks::JUNGLE_LOG()->setAxis(abs($dx) > abs($dz) ? Axis::X : Axis::Z);
			// Round relative to the trunk centre, including at negative world coordinates.
			$step = 1;
			do{
				$bx = $x + (int) round(0.5 + $dx * $step);
				$bz = $z + (int) round(0.5 + $dz * $step);
				$this->addLog($transaction, $bx, $y + $yy - 3 + ($step >> 1), $bz, $log);
			}while(++$step <= 4);
			for($depth = 1 + $random->nextBoundedInt(2); $depth >= 0; --$depth){
				$this->placeLeafDisc($transaction, $bx, $y + $yy - $depth, $bz, 1 + $depth, strict: true);
			}
		}

		foreach([3, 4, 5] as $depth => $radius){
			$this->placeLeafDisc($transaction, $x, $y + $this->treeHeight - $depth, $z, $radius, 2, strict: true);
		}

		$this->placeTrunkVines($transaction, $x, $y, $z, $this->treeHeight, $random, 3);
	}
}
