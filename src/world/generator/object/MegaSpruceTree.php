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
use pocketmine\block\VanillaBlocks;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function array_unshift;

final class MegaSpruceTree extends Tree{
	// Radii from the highest log down, measured around the four trunk columns.
	private const SPRUCE_CROWN = [1, 0, 0, 1, 2, 1, 1, 2, 3, 2, 2, 3, 4, 3];
	private const PINE_CROWN = [0, 1, 0, 2, 1, 2, 1, 3, 2, 3, 2, 4, 3, 3];

	public function __construct(private readonly bool $pine = false){
		parent::__construct(VanillaBlocks::SPRUCE_LOG(), VanillaBlocks::SPRUCE_LEAVES(), 13);
		$this->trunkWidth = 2;
		$this->taperedTrunk = true;
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 13 + $random->nextBoundedInt(3) + $random->nextBoundedInt(15);
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function getClearanceRadius(int $height) : int{
		return $height === 0 ? 1 : 2;
	}

	public function canPlaceObject(ChunkManager $world, int $x, int $y, int $z, Random $random) : bool{
		for($dx = -1; $dx <= 2; ++$dx){
			for($dz = -1; $dz <= 2; ++$dz){
				if(($dx < 0 || $dx > 1 || $dz < 0 || $dz > 1) &&
					$world->getBlockAt($x + $dx, $y, $z + $dz)->getTypeId() !== BlockTypeIds::AIR){
					return false;
				}
			}
		}
		return parent::canPlaceObject($world, $x, $y, $z, $random);
	}

	protected function placeTrunk(int $x, int $y, int $z, Random $random, int $trunkHeight, BlockTransaction $transaction) : void{
		parent::placeTrunk($x, $y, $z, $random, $trunkHeight, $transaction);
		$podzol = VanillaBlocks::PODZOL();
		$patches = [[0, 0]];
		for($i = 0; $i < 4; ++$i){
			$patches[] = [$random->nextRange(-4, 4), $random->nextRange(-4, 4)];
		}
		foreach($patches as [$centerX, $centerZ]){
			for($dx = -2; $dx <= 2; ++$dx){
				for($dz = -2; $dz <= 2; ++$dz){
					if($dx * $dx + $dz * $dz > 6){
						continue;
					}
					$xx = $x + 1 + $centerX + $dx;
					$zz = $z + 1 + $centerZ + $dz;
					for($yy = $y + 2; $yy >= $y - 3; --$yy){
						$surface = $transaction->fetchBlockAt($xx, $yy, $zz);
						if($this->canGrowOn($surface) && $surface->getTypeId() !== BlockTypeIds::FARMLAND){
							$transaction->addBlockAt($xx, $yy, $zz, $podzol);
							break;
						}
						if($surface->isSolid()){
							break;
						}
					}
				}
			}
		}
		for($dx = 0; $dx < 2; ++$dx){
			for($dz = 0; $dz < 2; ++$dz){
				$transaction->addBlockAt($x + $dx, $y - 1, $z + $dz, $podzol);
			}
		}
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$top = $y + $this->treeHeight;
		$this->placeLeafDisc($transaction, $x, $top, $z, 0, 2);
		$radii = $this->pine ? self::PINE_CROWN : self::SPRUCE_CROWN;
		if($random->nextBoolean()){
			array_unshift($radii, $this->pine ? 1 : 0);
		}
		foreach($radii as $depth => $radius){
			if($depth >= $this->treeHeight){
				break;
			}
			$this->placeLeafDisc($transaction, $x, $top - $depth - 1, $z, $radius, 2, strict: true);
		}
	}
}
