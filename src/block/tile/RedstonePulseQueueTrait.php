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

namespace pocketmine\block\tile;

use pocketmine\nbt\tag\CompoundTag;
use function array_key_first;
use function ksort;
use function max;
use function sort;

/** @internal */
trait RedstonePulseQueueTrait{
	/** @var array<int, int> Due tick to number of queued pulses */
	private array $redstonePulses = [];

	// PHP 8.1 does not support constants in traits.
	private static function redstonePulsesTag() : string{
		return "PMMP_RedstonePulses"; // int[], remaining ticks
	}

	private function loadRedstonePulses(CompoundTag $nbt) : void{
		$this->redstonePulses = [];
		$delays = $nbt->getIntArray(self::redstonePulsesTag(), []);
		sort($delays);
		foreach($delays as $delay){
			if($delay >= 1 && $delay <= 4){
				$this->queueRedstonePulse($delay);
			}
		}
	}

	// Pending actions belong to the world, never to the block item.
	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		if($this->redstonePulses !== []){
			$tick = $this->position->getWorld()->getServer()->getTick();
			$delays = [];
			foreach($this->redstonePulses as $due => $count){
				for($i = 0; $i < $count; ++$i){
					$delays[] = max(1, $due - $tick);
				}
			}
			$nbt->setIntArray(self::redstonePulsesTag(), $delays);
		}
		return $nbt;
	}

	protected function readItemData(CompoundTag $nbt) : void{
		$data = clone $nbt;
		$data->removeTag(self::redstonePulsesTag());
		$this->readSaveData($data);
	}

	public function queueRedstonePulse(int $delay, int $count = 1) : void{
		$world = $this->position->getWorld();
		$due = $world->getServer()->getTick() + $delay;
		$this->redstonePulses[$due] = ($this->redstonePulses[$due] ?? 0) + $count;
		ksort($this->redstonePulses);
		$world->scheduleDelayedBlockUpdate($this->position, $delay);
	}

	public function takeDueRedstonePulses(int $tick) : int{
		$count = 0;
		foreach($this->redstonePulses as $due => $pulses){
			if($due > $tick){
				break;
			}
			$count += $pulses;
			unset($this->redstonePulses[$due]);
		}
		if(($next = array_key_first($this->redstonePulses)) !== null){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, max(1, $next - $tick));
		}
		return $count;
	}
}
