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
use pocketmine\math\Axis;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function abs;
use function cos;
use function max;
use function round;
use function sin;
use const M_PI;

/**
 * Branched ("fancy") oak tree with rounded leaf clusters.
 */
final class BigOakTree extends Tree{
	private int $trunkTopY = 0;

	public function __construct(){
		parent::__construct(VanillaBlocks::OAK_LOG(), VanillaBlocks::OAK_LEAVES(), 10);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 5 + $random->nextBoundedInt(12);
		$this->trunkTopY = max(3, (int) ($this->treeHeight * 0.618));
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight - 1;
	}

	protected function getClearanceRadius(int $height) : int{
		return 0;
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$this->placeLeafCluster($transaction, $x, $y + $this->treeHeight - 1, $z);

		$branchCount = 3 + $random->nextBoundedInt(4);
		$minStartY = max(2, (int) ($this->treeHeight * 0.3));
		$maxStartY = max($minStartY, $this->trunkTopY - 1);

		for($i = 0; $i < $branchCount; ++$i){
			$startY = $minStartY + $random->nextBoundedInt($maxStartY - $minStartY + 1);
			$angle = ($i / $branchCount) * 2 * M_PI + $random->nextFloat() * 0.8;
			$reach = 2 + $random->nextBoundedInt(3);
			$endX = $x + (int) round(cos($angle) * $reach);
			$endZ = $z + (int) round(sin($angle) * $reach);
			$endY = $y + $startY + 1 + $random->nextBoundedInt(2);

			$this->placeBranch($transaction, $x, $y + $startY, $z, $endX, $endY, $endZ);
			$this->placeLeafCluster($transaction, $endX, $endY, $endZ);
		}
	}

	private function placeBranch(BlockTransaction $transaction, int $x0, int $y0, int $z0, int $x1, int $y1, int $z1) : void{
		$dx = $x1 - $x0;
		$dy = $y1 - $y0;
		$dz = $z1 - $z0;
		$steps = max(abs($dx), abs($dy), abs($dz));
		if($steps === 0){
			return;
		}

		$axis = match(true){
			abs($dx) >= abs($dy) && abs($dx) >= abs($dz) => Axis::X,
			abs($dz) >= abs($dy) => Axis::Z,
			default => Axis::Y,
		};
		$log = VanillaBlocks::OAK_LOG()->setAxis($axis);

		for($i = 1; $i <= $steps; ++$i){
			$px = $x0 + (int) round(($dx * $i) / $steps);
			$py = $y0 + (int) round(($dy * $i) / $steps);
			$pz = $z0 + (int) round(($dz * $i) / $steps);
			$this->addLog($transaction, $px, $py, $pz, $log);
		}
	}

	private function placeLeafCluster(BlockTransaction $transaction, int $x, int $y, int $z) : void{
		foreach([-1 => 2, 0 => 3, 1 => 2, 2 => 1] as $yOff => $radius){
			$this->placeLeafDisc($transaction, $x, $y + $yOff, $z, $radius);
		}
	}
}
