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

namespace pocketmine\block\utils;

use Generator;
use pocketmine\block\ActivatorRail;
use pocketmine\block\PoweredRail;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\world\World;

/**
 * @phpstan-require-extends \pocketmine\block\StraightOnlyRail
 */
trait RailPoweredByRedstoneTrait{
	use PoweredByRedstoneTrait;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		parent::describeBlockOnlyState($w);
		$w->bool($this->powered);
	}

	public function onPostPlace() : void{
		parent::onPostPlace();
		$this->updateRailPower();
	}

	public function onNearbyBlockChange() : void{
		parent::onNearbyBlockChange();
		$this->updateRailPower();
	}

	private function updateRailPower() : void{
		$world = $this->position->getWorld();
		$origin = $world->getBlock($this->position);
		if(!($origin instanceof PoweredRail || $origin instanceof ActivatorRail) || $origin->getTypeId() !== $this->getTypeId()){
			return;
		}

		// An input change can affect every rail within eight links, even if a closer rail
		// remains powered by a different input. Never treat a rail's stored state as an input.
		$inputs = [];
		foreach(self::walkPoweredRailLine($origin) as $rail){
			$powered = false;
			foreach(self::walkPoweredRailLine($rail) as $candidate){
				$pos = $candidate->position;
				$hash = World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
				if($inputs[$hash] ??= RedstonePower::getInput($candidate) > 0){
					$powered = true;
					break;
				}
			}
			if($rail->isPowered() !== $powered){
				$world->setBlock($rail->position, (clone $rail)->setPowered($powered));
			}
		}
	}

	/** @return Generator<int, PoweredRail|ActivatorRail> */
	private static function walkPoweredRailLine(PoweredRail|ActivatorRail $origin) : Generator{
		$visited = [];
		$queue = [[$origin, 0]];
		for($index = 0; isset($queue[$index]); ++$index){
			[$rail, $distance] = $queue[$index];
			$pos = $rail->position;
			$hash = World::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
			if(isset($visited[$hash])){
				continue;
			}
			$visited[$hash] = true;
			yield $rail;
			if($distance >= 8){
				continue;
			}
			foreach($rail->getConnectedRails() as $other){
				if(($other instanceof PoweredRail || $other instanceof ActivatorRail) && $other->getTypeId() === $origin->getTypeId()){
					$queue[] = [$other, $distance + 1];
				}
			}
		}
	}
}
