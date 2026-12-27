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

use pocketmine\block\tile\TrialSpawner as TileTrialSpawner;
use pocketmine\block\utils\TrialChamberPlayerDetection;
use pocketmine\block\utils\TrialSpawnerRun;
use pocketmine\block\utils\TrialSpawnerState;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\item\Item;
use pocketmine\item\VanillaSpawnEgg;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\player\Player;
use function array_fill_keys;
use function array_keys;
use function count;
use function max;
use function min;
use function mt_rand;
use function time;

final class TrialSpawner extends Transparent implements Waterloggable{
	private const PLAYER_CHECK_TICKS = 20;
	private const EJECT_ITEM_TICKS = 30;
	private const COOLDOWN_SECONDS = 30 * 60;

	/** @var \WeakMap<Living, \WeakReference<TileTrialSpawner>>|null */
	private static ?\WeakMap $spawnersByMob = null;

	protected TrialSpawnerState $state = TrialSpawnerState::INACTIVE;
	protected bool $ominous = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->enum($this->state);
		$w->bool($this->ominous);
	}

	public function getState() : TrialSpawnerState{ return $this->state; }

	/** @return $this */
	public function setState(TrialSpawnerState $state) : self{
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
		return match($this->state){
			TrialSpawnerState::INACTIVE, TrialSpawnerState::COOLDOWN => 0,
			default => $this->ominous ? 8 : 4
		};
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}

	private function getTile() : ?TileTrialSpawner{
		$tile = $this->position->getWorld()->getTile($this->position);
		return $tile instanceof TileTrialSpawner ? $tile : null;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		$tile = $this->getTile();
		if(
			!$item instanceof VanillaSpawnEgg || $player === null || !$player->isCreative(true) ||
			$tile === null || $tile->getRunData() !== null ||
			($this->state !== TrialSpawnerState::INACTIVE && $this->state !== TrialSpawnerState::WAITING_FOR_PLAYERS)
		){
			return false;
		}
		$typeId = $item->getEntityTypeId();
		if($item->canSpawnEntity()){
			$tile->setEntityTypeId($typeId);
			$this->applyState(TrialSpawnerState::WAITING_FOR_PLAYERS);
			$this->resumeUpdates();
		}
		return true;
	}

	/** @internal Resumes player detection or a saved trial after the chunk loads. */
	public function resumeUpdates() : void{
		$tile = $this->getTile();
		if(
			$tile !== null && $tile->getNextUpdateTick() === 0 &&
			($tile->getRunData() !== null || (
				EntityFactory::getVanillaMobFactory($tile->getEntityTypeId()) !== null &&
				($this->state === TrialSpawnerState::INACTIVE || $this->state === TrialSpawnerState::WAITING_FOR_PLAYERS)
			))
		){
			$this->scheduleNextUpdate($tile, self::PLAYER_CHECK_TICKS);
		}
	}

	public function onNearbyBlockChange() : void{
		$this->resumeUpdates();
	}

	/** @internal Credits a mob's death to the spawner that created it. */
	public static function onMobDeath(Living $mob) : void{
		$reference = self::$spawnersByMob[$mob] ?? null;
		if($reference === null){
			return;
		}
		unset(self::$spawnersByMob[$mob]);
		$tile = $reference->get();
		if($tile !== null && !$tile->isClosed() && $tile->removeActiveMob($mob->getId())){
			$run = $tile->getRunData();
			if($run !== null){
				$tile->setRunData(new TrialSpawnerRun($run->players, min(128, $run->defeated + 1), $run->rewardIndex, $run->cooldownUntil));
			}
		}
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

		$run = $tile->getRunData();
		switch($this->state){
			case TrialSpawnerState::INACTIVE:
			case TrialSpawnerState::WAITING_FOR_PLAYERS:
				$this->detectPlayers($tile);
				break;
			case TrialSpawnerState::ACTIVE:
				if($run !== null){
					$this->tickTrial($tile, $run);
				}
				break;
			case TrialSpawnerState::WAITING_FOR_REWARD_EJECTION:
				if($run !== null){
					$this->applyState(TrialSpawnerState::EJECTING_REWARD);
					$this->playSound(LevelSoundEvent::TRIAL_SPAWNER_OPEN_SHUTTER);
					$this->scheduleNextUpdate($tile, self::EJECT_ITEM_TICKS);
				}
				break;
			case TrialSpawnerState::EJECTING_REWARD:
				if($run !== null){
					$this->ejectNextReward($tile, $run);
				}
				break;
			case TrialSpawnerState::COOLDOWN:
				if($run !== null && $run->cooldownUntil <= time()){
					$tile->setRunData(null);
					$this->applyState(TrialSpawnerState::WAITING_FOR_PLAYERS);
					$this->resumeUpdates();
				}elseif($run !== null){
					$this->scheduleNextUpdate($tile, self::getCooldownDelay($run));
				}
				break;
		}
	}

	private function detectPlayers(TileTrialSpawner $tile) : void{
		if(EntityFactory::getVanillaMobFactory($tile->getEntityTypeId()) === null){
			return;
		}
		$players = $this->getEligiblePlayers($tile);
		if($players === []){
			$this->applyState(TrialSpawnerState::WAITING_FOR_PLAYERS);
			$this->scheduleNextUpdate($tile, self::PLAYER_CHECK_TICKS);
			return;
		}

		$tile->setRunData(new TrialSpawnerRun($players));
		$this->applyState(TrialSpawnerState::ACTIVE);
		$this->broadcastEffect(LevelEvent::PARTICLE_TRIAL_SPAWNER_DETECTION, LevelSoundEvent::TRIAL_SPAWNER_DETECT_PLAYER);
		$this->scheduleNextUpdate($tile, $tile->getSpawnInterval($this->ominous));
	}

	/** @return list<string> */
	private function getEligiblePlayers(TileTrialSpawner $tile) : array{
		$players = [];
		$world = $this->position->getWorld();
		$centre = $this->position->add(0.5, 0.5, 0.5);
		foreach(TrialChamberPlayerDetection::nearbyPlayers($world, $centre, $tile->getRequiredPlayerRange()) as $player){
			$players[] = $player->getUniqueId()->toString();
			if(count($players) >= TrialSpawnerRun::MAX_PLAYERS){
				break;
			}
		}
		return $players;
	}

	private function tickTrial(TileTrialSpawner $tile, TrialSpawnerRun $run) : void{
		$typeId = $tile->getEntityTypeId();
		$mobFactory = EntityFactory::getVanillaMobFactory($typeId);
		if($mobFactory === null){
			return;
		}
		foreach($tile->getActiveMobs() as $id => $mob){
			if(!$mob->isAlive()){
				self::onMobDeath($mob);
			}elseif($mob->isClosed() || $mob->isFlaggedForDespawn() || $mob->getWorld() !== $this->position->getWorld()){
				$tile->removeActiveMob($id);
				unset(self::$spawnersByMob[$mob]);
			}
		}
		$run = $tile->getRunData() ?? $run;
		$currentPlayers = $this->getEligiblePlayers($tile);
		$joinedPlayers = array_fill_keys($run->players, true);
		foreach($currentPlayers as $uuid){
			if(count($joinedPlayers) >= TrialSpawnerRun::MAX_PLAYERS){
				break;
			}
			$joinedPlayers[$uuid] = true;
		}
		$playerCount = count($joinedPlayers);
		if($playerCount !== count($run->players)){
			$run = new TrialSpawnerRun(array_keys($joinedPlayers), $run->defeated);
			$tile->setRunData($run);
			$this->broadcastEffect(LevelEvent::PARTICLE_TRIAL_SPAWNER_DETECTION, LevelSoundEvent::TRIAL_SPAWNER_DETECT_PLAYER);
		}

		$limit = $tile->getEntityLimit($this->ominous, $playerCount);
		$activeMobs = count($tile->getActiveMobs());
		if($run->defeated >= $limit && $activeMobs === 0){
			$this->applyState(TrialSpawnerState::WAITING_FOR_REWARD_EJECTION);
			$this->scheduleNextUpdate($tile, self::EJECT_ITEM_TICKS);
			return;
		}
		if(
			$currentPlayers !== [] && $run->defeated + $activeMobs < $limit &&
			$activeMobs < $tile->getSimultaneousEntityLimit($this->ominous, $playerCount)
		){
			$this->spawnMob($tile, $mobFactory, $typeId === EntityIds::SQUID);
		}
		if(!$tile->isClosed()){
			$this->scheduleNextUpdate($tile, $tile->getSpawnInterval($this->ominous));
		}
	}

	/** @param \Closure(Location) : Living $mobFactory */
	private function spawnMob(TileTrialSpawner $tile, \Closure $mobFactory, bool $aquatic) : void{
		$world = $this->position->getWorld();
		$range = $tile->getSpawnRange($this->ominous);
		$centre = $this->position->add(0.5, 0.5, 0.5);
		for($attempt = 0; $attempt < 8; ++$attempt){
			$pos = $this->position->add(mt_rand(-$range, $range) + 0.5, mt_rand(-1, 1), mt_rand(-$range, $range) + 0.5);
			if(
				$pos->distanceSquared($centre) > $range ** 2 ||
				!$world->isInWorld($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()) ||
				!$world->isInLoadedTerrain($pos)
			){
				continue;
			}
			$block = $world->getBlock($pos);
			if($aquatic ? !$block instanceof Water : (!$block->getSide(Facing::DOWN)->isSolid() || $block instanceof Liquid)){
				continue;
			}
			if(!TrialChamberPlayerDetection::hasLineOfSight($world, $centre, $pos->add(0, 0.5, 0))){
				continue;
			}
			$location = Location::fromObject($pos, $world, mt_rand(0, 359), 0);
			$mob = $mobFactory($location);
			if($world->getCollisionBlocks($mob->getBoundingBox()) !== [] || $world->getCollidingEntities($mob->getBoundingBox(), $mob) !== []){
				$mob->close();
				continue;
			}
			$tile->addActiveMob($mob);
			self::$spawnersByMob ??= new \WeakMap();
			self::$spawnersByMob[$mob] = \WeakReference::create($tile);
			$mob->spawnToAll();
			$this->broadcastEffect(LevelEvent::PARTICLE_TRIAL_SPAWNER_SPAWNING, LevelSoundEvent::TRIAL_SPAWNER_SPAWN_MOB);
			return;
		}
	}

	private function ejectNextReward(TileTrialSpawner $tile, TrialSpawnerRun $run) : void{
		$rewards = $tile->getRewards();
		$rewardCopies = count($rewards) * count($run->players);
		if($run->rewardIndex >= $rewardCopies){
			$cooldown = new TrialSpawnerRun($run->players, $run->defeated, $run->rewardIndex, time() + self::COOLDOWN_SECONDS);
			$tile->setRunData($cooldown);
			$this->applyState(TrialSpawnerState::COOLDOWN);
			$this->playSound(LevelSoundEvent::TRIAL_SPAWNER_CLOSE_SHUTTER);
			$this->scheduleNextUpdate($tile, self::getCooldownDelay($cooldown));
			return;
		}

		$reward = $rewards[$run->rewardIndex % count($rewards)];
		$tile->setRunData(new TrialSpawnerRun($run->players, $run->defeated, $run->rewardIndex + 1));
		$this->position->getWorld()->dropItem($this->position->add(0.5, 1.125, 0.5), $reward);
		$this->broadcastEffect(LevelEvent::PARTICLE_TRIAL_SPAWNER_EJECTING, LevelSoundEvent::TRIAL_SPAWNER_EJECT_ITEM);
		if(!$tile->isClosed()){
			$this->scheduleNextUpdate($tile, self::EJECT_ITEM_TICKS);
		}
	}

	private static function getCooldownDelay(TrialSpawnerRun $run) : int{
		return min(600, max(1, ($run->cooldownUntil - time()) * 20));
	}

	private function applyState(TrialSpawnerState $state) : void{
		if($this->state !== $state){
			$this->state = $state;
			$this->position->getWorld()->setBlock($this->position, $this);
		}
	}

	private function scheduleNextUpdate(TileTrialSpawner $tile, int $delay) : void{
		$world = $this->position->getWorld();
		$tile->setNextUpdateTick($world->getServer()->getTick() + $delay);
		$world->scheduleDelayedBlockUpdate($this->position, $delay);
	}

	private function playSound(string $event) : void{
		$this->position->getWorld()->broadcastPacketToViewers($this->position, LevelSoundEventPacket::nonActorSound($event, $this->position, false));
	}

	private function broadcastEffect(int $event, string $sound) : void{
		$centre = $this->position->add(0.5, 0.5, 0.5);
		$this->position->getWorld()->broadcastPacketToViewers($centre, LevelEventPacket::create($event, 0, $centre));
		$this->playSound($sound);
	}
}
