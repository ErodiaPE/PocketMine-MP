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

use pocketmine\block\tile\Vault as TileVault;
use pocketmine\block\utils\FacesOppositePlacingPlayerTrait;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\block\utils\TrialChamberPlayerDetection;
use pocketmine\block\utils\VaultState;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use function array_shift;

final class Vault extends Transparent implements HorizontalFacing{
	use FacesOppositePlacingPlayerTrait;

	private const ACTIVATION_CHECK_TICKS = 20;
	private const UNLOCK_TICKS = 14;
	private const EJECT_ITEM_TICKS = 5;

	protected VaultState $state = VaultState::INACTIVE;
	protected bool $ominous = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->horizontalFacing($this->facing);
		$w->enum($this->state);
		$w->bool($this->ominous);
	}

	public function getState() : VaultState{ return $this->state; }

	/** @return $this */
	public function setState(VaultState $state) : self{
		$this->state = $state;
		return $this;
	}

	public function isOminous() : bool{ return $this->ominous; }

	/** @return $this */
	public function setOminous(bool $ominous) : self{
		$this->ominous = $ominous;
		return $this;
	}

	public function getLightLevel() : int{
		return $this->state === VaultState::INACTIVE ? 6 : 12;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}

	private function getTile() : ?TileVault{
		$tile = $this->position->getWorld()->getTile($this->position);
		return $tile instanceof TileVault ? $tile : null;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		$tile = $this->getTile();
		if($tile === null || $player === null || $player->isSpectator() || !$player->isAlive() || $item->isNull()){
			return false;
		}
		$key = $tile->getKey() ?? ($this->ominous ? VanillaItems::OMINOUS_TRIAL_KEY() : VanillaItems::TRIAL_KEY());
		if($key->isNull() || !$item->equals($key) || $item->getCount() < $key->getCount()){
			return false;
		}

		$world = $this->position->getWorld();
		$centre = $this->position->add(0.5, 0.5, 0.5);
		$uuid = $player->getUniqueId()->toString();
		$rewards = $tile->getRewards();
		$range = $this->state === VaultState::ACTIVE ? $tile->getDeactivationRange() : $tile->getActivationRange();
		if(
			$this->state === VaultState::UNLOCKING || $this->state === VaultState::EJECTING ||
			$tile->hasPendingRewardData() || $rewards === [] ||
			$player->getPosition()->distanceSquared($centre) > $range ** 2 ||
			!TrialChamberPlayerDetection::hasLineOfSight($world, $centre, $player->getEyePos())
		){
			$this->playSound(LevelSoundEvent::VAULT_INSERT_ITEM_FAIL);
			return true;
		}
		if($tile->hasRewardedPlayer($uuid)){
			$this->playSound(LevelSoundEvent::VAULT_REJECT_REWARDED_PLAYER);
			return true;
		}

		$tile->setPendingRewards($rewards);
		$tile->rewardPlayer($uuid);
		if($player->hasFiniteResources()){
			$item->pop($key->getCount());
		}
		$this->applyState(VaultState::UNLOCKING);
		$this->playSound(LevelSoundEvent::VAULT_INSERT_ITEM);
		$this->scheduleNextUpdate($tile, self::UNLOCK_TICKS);
		return true;
	}

	/** @internal Resumes activation or reward ejection after the chunk loads. */
	public function resumeUpdates() : void{
		$tile = $this->getTile();
		if($tile === null || $tile->getNextUpdateTick() !== 0){
			return;
		}
		if($this->state === VaultState::UNLOCKING || $this->state === VaultState::EJECTING){
			$this->scheduleNextUpdate($tile, $this->state === VaultState::UNLOCKING ? self::UNLOCK_TICKS : self::EJECT_ITEM_TICKS);
		}elseif($tile->getRewards() !== []){
			$this->scheduleNextUpdate($tile, self::ACTIVATION_CHECK_TICKS);
		}
	}

	public function onNearbyBlockChange() : void{
		$this->resumeUpdates();
	}

	public function onScheduledUpdate() : void{
		$tile = $this->getTile();
		if($tile === null || $tile->getNextUpdateTick() === 0){
			return;
		}
		$world = $this->position->getWorld();
		$remainingTicks = $tile->getNextUpdateTick() - $world->getServer()->getTick();
		if($remainingTicks > 0){
			$world->scheduleDelayedBlockUpdate($this->position, $remainingTicks);
			return;
		}
		$tile->setNextUpdateTick(0);

		switch($this->state){
			case VaultState::INACTIVE:
			case VaultState::ACTIVE:
				$this->updateActivation($tile);
				break;
			case VaultState::UNLOCKING:
				$this->applyState(VaultState::EJECTING);
				$this->playSound(LevelSoundEvent::VAULT_OPEN_SHUTTER);
				$this->scheduleNextUpdate($tile, self::EJECT_ITEM_TICKS);
				break;
			case VaultState::EJECTING:
				$this->ejectNextReward($tile);
				break;
		}
	}

	private function updateActivation(TileVault $tile) : void{
		$world = $this->position->getWorld();
		$centre = $this->position->add(0.5, 0.5, 0.5);
		$range = $this->state === VaultState::ACTIVE ? $tile->getDeactivationRange() : $tile->getActivationRange();
		$rewards = $tile->getRewards();
		$active = false;
		if($rewards !== []){
			foreach(TrialChamberPlayerDetection::nearbyPlayers($world, $centre, $range) as $player){
				if(!$tile->hasRewardedPlayer($player->getUniqueId()->toString())){
					$active = true;
					break;
				}
			}
		}
		$newState = $active ? VaultState::ACTIVE : VaultState::INACTIVE;
		if($newState !== $this->state){
			$tile->setDisplayItem($active ? $rewards[0] : null);
			$this->applyState($newState);
			$this->playSound($active ? LevelSoundEvent::VAULT_ACTIVATE : LevelSoundEvent::VAULT_DEACTIVATE);
		}
		if($rewards !== []){
			$this->scheduleNextUpdate($tile, self::ACTIVATION_CHECK_TICKS);
		}
	}

	private function ejectNextReward(TileVault $tile) : void{
		$pending = $tile->getPendingRewards();
		$reward = array_shift($pending);
		if($reward === null){
			if(!$tile->hasPendingRewardData()){
				$this->playSound(LevelSoundEvent::VAULT_CLOSE_SHUTTER);
				$this->applyState(VaultState::INACTIVE);
				$this->updateActivation($tile);
			}
			return;
		}

		$tile->setPendingRewards($pending);
		$this->position->getWorld()->dropItem($this->position->add(0.5, 1.125, 0.5), $reward);
		$this->playSound(LevelSoundEvent::VAULT_EJECT_ITEM);
		if(!$tile->isClosed()){
			$this->scheduleNextUpdate($tile, self::EJECT_ITEM_TICKS);
		}
	}

	private function applyState(VaultState $state) : void{
		$this->state = $state;
		$this->position->getWorld()->setBlock($this->position, $this);
	}

	private function scheduleNextUpdate(TileVault $tile, int $delay) : void{
		$world = $this->position->getWorld();
		$tile->setNextUpdateTick($world->getServer()->getTick() + $delay);
		$world->scheduleDelayedBlockUpdate($this->position, $delay);
	}

	private function playSound(string $event) : void{
		$this->position->getWorld()->broadcastPacketToViewers($this->position, LevelSoundEventPacket::nonActorSound($event, $this->position, false));
	}
}
