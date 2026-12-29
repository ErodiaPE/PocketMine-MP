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
		return $height === 0 ? 0 : 2;
	}

	protected function placeTrunk(int $x, int $y, int $z, Random $random, int $trunkHeight, BlockTransaction $transaction) : void{
		[$dx, , $dz] = Facing::OFFSET[Facing::HORIZONTAL[$random->nextBoundedInt(4)]];
		$bendHeight = $trunkHeight - 2 - $random->nextBoundedInt(2);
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
		$x = $this->crownX;
		$z = $this->crownZ;
		$top = $y + $this->treeHeight;

		//short stubs hanging under the crown
		for($i = $random->nextBoundedInt(3); $i >= 0; --$i){
			[$dx, , $dz] = Facing::OFFSET[Facing::HORIZONTAL[$random->nextBoundedInt(4)]];
			$bx = $x + ($dx > 0 ? 2 : ($dx < 0 ? -1 : $random->nextBoundedInt(2)));
			$bz = $z + ($dz > 0 ? 2 : ($dz < 0 ? -1 : $random->nextBoundedInt(2)));
			for($yy = $top - 2 - $random->nextBoundedInt(3); $yy <= $top - 1; ++$yy){
				$this->addLog($transaction, $bx, $yy, $bz, $this->trunkBlock);
			}
		}

		$this->placeLeafDisc($transaction, $x, $top - 1, $z, 3, 2);
		$this->placeLeafDisc($transaction, $x, $top, $z, 2, 2);
		$this->placeLeafDisc($transaction, $x, $top - 2, $z, 3, 2);
	}
}
