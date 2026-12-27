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

use pocketmine\block\utils\SculkVibration;
use pocketmine\nbt\tag\ByteTag;

class SculkSensor extends PreservedDataTile{
	private const TAG_LAST_FREQUENCY = "PMMP_LastVibrationFrequency";
	private const TAG_SIGNAL_STRENGTH = "PMMP_SignalStrength";

	private ?SculkVibration $pendingVibration = null;
	private int $phaseEnd = 0;

	public function getLastVibrationFrequency() : int{
		return $this->getRedstoneValue(self::TAG_LAST_FREQUENCY);
	}

	public function setLastVibrationFrequency(int $frequency) : void{
		$this->setRedstoneValue(self::TAG_LAST_FREQUENCY, $frequency);
	}

	public function getSignalStrength() : int{
		return $this->getRedstoneValue(self::TAG_SIGNAL_STRENGTH);
	}

	public function setSignalStrength(int $strength) : void{
		$this->setRedstoneValue(self::TAG_SIGNAL_STRENGTH, $strength);
	}

	private function getRedstoneValue(string $name) : int{
		$value = $this->getStoredInteger($name);
		return $value !== null && $value >= 0 && $value <= 15 ? $value : 0;
	}

	private function setRedstoneValue(string $name, int $value) : void{
		if($value < 0 || $value > 15){
			throw new \InvalidArgumentException("Redstone value must be in range 0 ... 15");
		}
		$this->setStoredTag($name, new ByteTag($value));
	}

	public function getPhaseEnd() : int{
		return $this->phaseEnd;
	}

	public function setPhaseEnd(int $tick) : void{
		if($tick < 0){
			throw new \InvalidArgumentException("Phase end must be non-negative");
		}
		$this->phaseEnd = $tick;
	}

	public function getPendingVibration() : ?SculkVibration{
		return $this->pendingVibration;
	}

	public function setPendingVibration(SculkVibration $vibration) : bool{
		if($this->pendingVibration !== null){
			return false;
		}
		$this->pendingVibration = $vibration;
		return true;
	}

	public function takePendingVibration() : ?SculkVibration{
		$vibration = $this->pendingVibration;
		$this->pendingVibration = null;
		return $vibration;
	}
}
