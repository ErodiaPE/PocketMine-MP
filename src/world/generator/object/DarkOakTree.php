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
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function abs;

/**
 * Dark oak and pale oak share the same 2x2 shape.
 */
final class DarkOakTree extends Tree{
	private int $crownX = 0;
	private int $crownZ = 0;

	public function __construct(Block $trunkBlock, Block $leafBlock, bool $vines = false){
		parent::__construct($trunkBlock, $leafBlock, 6, $vines);
		$this->trunkWidth = 2;
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 6 + $random->nextBoundedInt(3) + $random->nextBoundedInt(2);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function getClearanceRadius(int $height) : int{
		return $height === 0 ? 0 : ($height >= $this->treeHeight - 1 ? 2 : 1);
	}

	protected function placeTrunk(int $x, int $y, int $z, Random $random, int $trunkHeight, BlockTransaction $transaction) : void{
		[$dx, , $dz] = Facing::OFFSET[Facing::HORIZONTAL[$random->nextBoundedInt(4)]];
		$bendHeight = $trunkHeight - $random->nextBoundedInt(4);
		$bendSteps = $random->nextBoundedInt(3);
		$this->crownX = $x;
		$this->crownZ = $z;

		for($xx = 0; $xx < 2; ++$xx){
			for($zz = 0; $zz < 2; ++$zz){
				$transaction->addBlockAt($x + $xx, $y - 1, $z + $zz, VanillaBlocks::DIRT());
			}
		}
		for($height = 0; $height < $trunkHeight; ++$height){
			if($height >= $bendHeight && $bendSteps > 0){
				$this->crownX += $dx;
				$this->crownZ += $dz;
				--$bendSteps;
			}
			for($xx = 0; $xx < 2; ++$xx){
				for($zz = 0; $zz < 2; ++$zz){
					$this->addLog($transaction, $this->crownX + $xx, $y + $height, $this->crownZ + $zz, $this->trunkBlock);
				}
			}
		}
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$cx = $this->crownX;
		$cz = $this->crownZ;
		$top = $y + $this->treeHeight;

		// Lower skirt, broad middle layer, then a 24-leaf cross with an optional cap.
		for($dx = -3; $dx <= 4; ++$dx){
			for($dz = -3; $dz <= 4; ++$dz){
				if(abs($dx) < 3 || abs($dz) < 3){
					$this->addLeaf($transaction, $cx + $dx, $top - 1, $cz + $dz);
				}
				if($dx >= -2 && $dx <= 3 && $dz >= -2 && $dz <= 3){
					$this->addLeaf($transaction, $cx + $dx, $top - 2, $cz + $dz);
				}
			}
		}
		$this->placeLeafDisc($transaction, $cx, $top, $cz, 2, 2, strict: true);
		if($random->nextBoolean()){
			$this->placeLeafDisc($transaction, $cx, $top + 1, $cz, 0, 2);
		}

		// Each of the twelve positions around the original trunk can form a hanging limb.
		for($dx = -1; $dx <= 2; ++$dx){
			for($dz = -1; $dz <= 2; ++$dz){
				if(($dx >= 0 && $dx <= 1 && $dz >= 0 && $dz <= 1) || $random->nextBoundedInt(3) !== 0){
					continue;
				}
				$length = 2 + $random->nextBoundedInt(3);
				for($i = 0; $i < $length; ++$i){
					$this->addLog($transaction, $x + $dx, $top - 2 - $i, $z + $dz, $this->trunkBlock);
				}
				$this->placeLeafDisc($transaction, $cx + $dx, $top - 1, $cz + $dz, 1);
				$this->placeLeafDisc($transaction, $cx + $dx, $top - 2, $cz + $dz, 2);
			}
		}
	}
}
