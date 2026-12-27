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

use pocketmine\block\tile\SculkSensor as TileSculkSensor;
use pocketmine\block\tile\SculkShrieker as TileSculkShrieker;
use pocketmine\block\utils\AnalogRedstoneSignalEmitter;
use pocketmine\block\utils\AnalogRedstoneSignalEmitterTrait;
use pocketmine\block\utils\SculkSensorPhase;
use pocketmine\block\utils\SculkVibration;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use function floor;
use function max;

class SculkSensor extends Transparent implements AnalogRedstoneSignalEmitter, Waterloggable{
	use AnalogRedstoneSignalEmitterTrait;
	private const COOLDOWN_TICKS = 10;

	protected SculkSensorPhase $phase = SculkSensorPhase::INACTIVE;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->enum($this->phase);
	}

	public function readStateFromWorld() : Block{
		parent::readStateFromWorld();
		$tile = $this->getTile();
		$this->signalStrength = $this->phase === SculkSensorPhase::ACTIVE ? ($tile?->getSignalStrength() ?? 0) : 0;
		return $this;
	}

	public function writeStateToWorld() : void{
		parent::writeStateToWorld();
		$this->getTile()?->setSignalStrength($this->signalStrength);
	}

	private function getTile() : ?TileSculkSensor{
		if(!$this->position->isValid()){
			return null;
		}
		$tile = $this->position->getWorld()->getTile($this->position);
		return $tile instanceof TileSculkSensor ? $tile : null;
	}

	public function getLastVibrationFrequency() : int{
		return $this->phase === SculkSensorPhase::ACTIVE ? ($this->getTile()?->getLastVibrationFrequency() ?? 0) : 0;
	}

	protected function getRange() : int{
		return 8;
	}

	protected function acceptsFrequency(int $frequency) : bool{
		return true;
	}

	public function getPhase() : SculkSensorPhase{ return $this->phase; }

	/** @return $this */
	public function setPhase(SculkSensorPhase $phase) : self{
		$this->phase = $phase;
		return $this;
	}

	protected function getActiveTicks() : int{
		return 30;
	}

	public function getLightLevel() : int{
		return 1;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}

	public function isAffectedBySilkTouch() : bool{
		return true;
	}

	protected function getXpDropAmount() : int{
		return 5;
	}

	public function getSupportType(int $facing) : SupportType{
		return $facing === Facing::DOWN ? SupportType::FULL : SupportType::NONE;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->trim(Facing::UP, 0.5)];
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		if($entity instanceof Living && (!$entity instanceof Player || !$entity->isSpectator())){
			$this->receiveVibration($this->position->add(0.5, 0.5, 0.5), 1, $entity instanceof Player ? $entity : null);
		}
		return true;
	}

	/**
	 * Queues a vibration if the sensor can hear it. This includes the time needed to cross the distance.
	 */
	public function receiveVibration(Vector3 $origin, int $frequency, ?Player $causingPlayer = null) : bool{
		if($this->phase !== SculkSensorPhase::INACTIVE || $frequency < 1 || $frequency > 15){
			return false;
		}
		$tile = $this->getTile();
		if($tile === null || $tile->getPendingVibration() !== null || !$this->acceptsFrequency($frequency)){
			return false;
		}

		$centre = $this->position->add(0.5, 0.5, 0.5);
		$world = $this->position->getWorld();
		$distance = $centre->distance($origin);
		$range = $this->getRange();
		if($distance > $range || SculkVibration::isOccluded($world, $origin, $centre)){
			return false;
		}
		$delay = max(1, (int) floor($distance));
		$strength = max(1, 15 - (int) floor(15 * $distance / $range));
		if(!$tile->setPendingVibration(new SculkVibration($frequency, $strength, $causingPlayer))){
			return false;
		}
		$this->schedulePhaseUpdate($tile, $delay);
		return true;
	}

	private function schedulePhaseUpdate(TileSculkSensor $tile, int $delay) : void{
		$world = $this->position->getWorld();
		$tile->setPhaseEnd($world->getServer()->getTick() + $delay);
		$world->scheduleDelayedBlockUpdate($this->position, $delay);
	}

	/** @internal Resumes a block phase read from disk. */
	public function resumeUpdates() : void{
		$tile = $this->getTile();
		if($tile !== null && $tile->getPhaseEnd() === 0 && $this->phase !== SculkSensorPhase::INACTIVE){
			$this->schedulePhaseUpdate($tile, $this->phase === SculkSensorPhase::ACTIVE ? $this->getActiveTicks() : self::COOLDOWN_TICKS);
		}
	}

	public function onNearbyBlockChange() : void{
		$this->resumeUpdates();
	}

	public function onScheduledUpdate() : void{
		$tile = $this->getTile();
		if($tile === null || $tile->getPhaseEnd() === 0){
			return;
		}
		$world = $this->position->getWorld();
		$remainingTicks = $tile->getPhaseEnd() - $world->getServer()->getTick();
		if($remainingTicks > 0){
			$world->scheduleDelayedBlockUpdate($this->position, $remainingTicks);
			return;
		}
		$tile->setPhaseEnd(0);
		switch($this->phase){
			case SculkSensorPhase::INACTIVE:
				$vibration = $tile->takePendingVibration();
				if($vibration !== null){
					$this->activate($tile, $vibration);
				}
				break;
			case SculkSensorPhase::ACTIVE:
				$this->phase = SculkSensorPhase::COOLDOWN;
				$this->signalStrength = 0;
				$world->setBlock($this->position, $this);
				if($this->getWater() === null){
					$world->broadcastPacketToViewers($this->position, LevelSoundEventPacket::nonActorSound(LevelSoundEvent::POWER_OFF_SCULK_SENSOR, $this->position, false));
				}
				$this->schedulePhaseUpdate($tile, self::COOLDOWN_TICKS);
				break;
			case SculkSensorPhase::COOLDOWN:
				$this->phase = SculkSensorPhase::INACTIVE;
				$world->setBlock($this->position, $this);
				break;
		}
	}

	private function activate(TileSculkSensor $tile, SculkVibration $vibration) : void{
		$this->phase = SculkSensorPhase::ACTIVE;
		$this->signalStrength = $vibration->signalStrength;
		$tile->setLastVibrationFrequency($vibration->frequency);
		$world = $this->position->getWorld();
		$world->setBlock($this->position, $this);
		if($this->getWater() === null){
			$world->broadcastPacketToViewers($this->position, LevelSoundEventPacket::nonActorSound(LevelSoundEvent::POWER_ON_SCULK_SENSOR, $this->position, false));
		}
		$this->schedulePhaseUpdate($tile, $this->getActiveTicks());

		$centre = $this->position->add(0.5, 0.5, 0.5);
		$player = $vibration->causingPlayer;
		if($player !== null && !$player->isClosed() && !$player->isSpectator() && $player->getWorld() === $world){
			foreach(SculkVibration::nearbyTiles($world, $centre, 8, TileSculkShrieker::class) as $shriekerTile){
				$shrieker = $shriekerTile->getBlock();
				if($shrieker instanceof SculkShrieker && !SculkVibration::isOccluded($world, $centre, $shriekerTile->getPosition()->add(0.5, 0.5, 0.5))){
					$shrieker->shriek();
				}
			}
		}

		foreach(Facing::ALL as $face){
			$amethyst = $this->getSide($face);
			if($amethyst->getTypeId() !== BlockTypeIds::AMETHYST){
				continue;
			}
			$origin = $amethyst->getPosition()->add(0.5, 0.5, 0.5);
			foreach(SculkVibration::nearbyTiles($world, $origin, 16, TileSculkSensor::class) as $sensorTile){
				$sensor = $sensorTile->getBlock();
				if($sensor instanceof SculkSensor){
					$sensor->receiveVibration($origin, $vibration->frequency, $player);
				}
			}
		}
	}
}
