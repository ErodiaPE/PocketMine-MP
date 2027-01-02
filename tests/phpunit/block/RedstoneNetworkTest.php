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

namespace pocketmine\block;

use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function array_map;
use function ksort;
use function mt_rand;
use function mt_srand;
use function shuffle;

final class RedstoneNetworkTest extends TestCase{

	/** Wires which lost their source must not keep each other powered, whatever the order of the updates. */
	public function testNetworksSettleOnTheStrengthOfTheirRemainingSources() : void{
		mt_srand(1);
		for($i = 0; $i < 12; ++$i){
			$world = new RedstoneTestWorld();
			$wires = [];
			$sources = [];
			for($x = 0; $x < 7; ++$x){
				for($z = 0; $z < 7; ++$z){
					$y = mt_rand(0, 3) === 0 ? 65 : 64;
					$world->setBlock(new Vector3($x, $y - 1, $z), mt_rand(0, 3) === 0 ? VanillaBlocks::GLASS() : VanillaBlocks::STONE());
					$pos = new Vector3($x, $y, $z);
					if(mt_rand(0, 9) === 0){
						$sources[] = $pos;
					}elseif(mt_rand(0, 9) < 8){
						$world->setBlock($pos, VanillaBlocks::REDSTONE_WIRE());
						$wires[] = $pos;
					}
				}
			}
			for($step = 0; $step < 6; ++$step){
				foreach($sources as $source){
					$world->setBlock($source, VanillaBlocks::TARGET()->setOutputSignalStrength(mt_rand(0, 1) * mt_rand(1, 15)));
				}
				$actual = self::settle($world, $wires);
				foreach($wires as $wire){
					$world->setBlock($wire, VanillaBlocks::REDSTONE_WIRE());
				}
				self::assertSame(self::settle($world, $wires), $actual);
			}
		}
	}

	/**
	 * @param Vector3[] $wires
	 * @return int[] state IDs
	 */
	private static function settle(RedstoneTestWorld $world, array $wires) : array{
		$states = [];
		do{
			$before = $states;
			shuffle($wires);
			foreach($wires as $wire){
				$world->getBlock($wire)->onNearbyBlockChange();
			}
			$states = array_map(fn(Block $block) => $block->getStateId(), $world->blocks);
			ksort($states);
		}while($states !== $before);
		return $states;
	}
}

class RedstoneTestWorld extends World{
	/** @var array<int, Block> */
	public array $blocks = [];

	/** @phpstan-ignore constructor.missingParentCall */
	public function __construct(){}

	public function __destruct(){}

	public function isLoaded() : bool{
		return true;
	}

	public function getBlockAt(int $x, int $y, int $z, bool $cached = true, bool $addToCache = true) : Block{
		$block = clone ($this->blocks[World::blockHash($x, $y, $z)] ?? VanillaBlocks::AIR());
		$block->position($this, $x, $y, $z);
		return $block;
	}

	public function setBlock(Vector3 $pos, Block $block, bool $update = true) : void{
		$this->blocks[World::blockHash((int) $pos->x, (int) $pos->y, (int) $pos->z)] = clone $block;
	}
}
