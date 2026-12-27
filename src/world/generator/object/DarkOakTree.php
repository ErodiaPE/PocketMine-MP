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
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;

/**
 * Dark oak and pale oak share the same 2x2 shape.
 */
final class DarkOakTree extends Tree{

	public function __construct(Block $trunkBlock, Block $leafBlock){
		parent::__construct($trunkBlock, $leafBlock, 6);
		$this->trunkWidth = 2;
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 6 + $random->nextBoundedInt(3);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$top = $y + $this->treeHeight;

		//short stubs hanging under the crown
		for($i = $random->nextBoundedInt(3); $i >= 0; --$i){
			[$dx, , $dz] = Facing::OFFSET[Facing::HORIZONTAL[$random->nextBoundedInt(4)]];
			$bx = $x + ($dx > 0 ? 2 : ($dx < 0 ? -1 : $random->nextBoundedInt(2)));
			$bz = $z + ($dz > 0 ? 2 : ($dz < 0 ? -1 : $random->nextBoundedInt(2)));
			for($yy = $top - 2 - $random->nextBoundedInt(2); $yy <= $top - 2; ++$yy){
				$this->addLog($transaction, $bx, $yy, $bz, $this->trunkBlock);
			}
		}

		$this->placeLeafDisc($transaction, $x, $top - 2, $z, 2, 2);
		$this->placeLeafDisc($transaction, $x, $top - 1, $z, 3, 2);
		$this->placeLeafDisc($transaction, $x, $top, $z, 2, 2);
		$this->placeLeafDisc($transaction, $x, $top + 1, $z, 0, 2);
	}
}
