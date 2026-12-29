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

namespace pocketmine\entity;

use pocketmine\event\entity\EntityRegainHealthEvent;
use pocketmine\item\Harness;
use pocketmine\item\Item;
use pocketmine\item\Snowball;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\player\Player;
use pocketmine\world\Dimension;
use pocketmine\world\particle\HappyVillagerParticle;
use function atan2;
use function intdiv;
use function max;
use function min;
use function mt_rand;
use function rad2deg;

class HappyGhast extends Living implements Ageable{
	public const GROWTH_TICKS = 20 * 60 * 20;

	private const TAG_IS_BABY = "IsBaby";
	private const TAG_GROWTH_TICKS = "PMMP_GrowthTicks";
	private const TAG_HOME = "PMMP_Home";
	private const BABY_SCALE = 0.2375;
	private const SEARCH_RADIUS = 16;
	private const FLIGHT_UPDATE_TICKS = 20;

	private int $growthTicks = 0;
	private int $flightTicks = 0;
	private int $regenerationTicks = 0;
	private Vector3 $home;
	private ?Vector3 $flightTarget = null;

	public static function getNetworkTypeId() : string{ return EntityIds::HAPPY_GHAST; }

	protected function getInitialSizeInfo() : EntitySizeInfo{
		return new EntitySizeInfo(4.0, 4.0);
	}

	public function getName() : string{
		return $this->isBaby() ? "Ghastling" : "Happy Ghast";
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->setHasGravity(false);
		if($nbt->getByte(self::TAG_IS_BABY, 0) !== 0){
			$this->setBaby(true);
			$this->growthTicks = max(1, min(self::GROWTH_TICKS, $nbt->getInt(self::TAG_GROWTH_TICKS, self::GROWTH_TICKS)));
		}
		$this->home = $nbt->getTag(self::TAG_HOME) === null ?
			$this->location->asVector3() : EntityDataHelper::parseVec3($nbt, self::TAG_HOME, false);
		// Avoid updating every ghast's AI on the same tick when a chunk is loaded.
		$this->flightTicks = $this->getId() % self::FLIGHT_UPDATE_TICKS;
	}

	public function saveNBT() : CompoundTag{
		return parent::saveNBT()
			->setByte(self::TAG_IS_BABY, $this->isBaby() ? 1 : 0)
			->setInt(self::TAG_GROWTH_TICKS, $this->growthTicks)
			->setTag(self::TAG_HOME, new ListTag([
				new DoubleTag($this->home->x),
				new DoubleTag($this->home->y),
				new DoubleTag($this->home->z)
			]));
	}

	public function getPickedItem() : ?Item{
		return VanillaItems::HAPPY_GHAST_SPAWN_EGG();
	}

	public function isBaby() : bool{
		return $this->growthTicks > 0;
	}

	public function setBaby(bool $baby) : void{
		if($this->isBaby() === $baby){
			return;
		}
		$this->growthTicks = $baby ? self::GROWTH_TICKS : 0;
		$this->setScale($baby ? self::BABY_SCALE : 1.0);
	}

	public function canBreathe() : bool{
		return $this->isBaby() || parent::canBreathe();
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		if(!$this->isBaby() || !$this->isAlive() || $player->isSpectator()){
			return false;
		}
		$inventory = $player->getInteractionHand()->getInventory($player);
		$item = $inventory->getItemInHand();
		if(!$item instanceof Snowball || $item->isNull()){
			return false;
		}
		if($player->hasFiniteResources()){
			$item->pop();
			$inventory->setItemInHand($item);
		}
		$this->home = $this->location->asVector3();
		$this->advanceGrowth(intdiv(self::GROWTH_TICKS, 10));
		$this->getWorld()->addParticle($this->getEyePos(), new HappyVillagerParticle());
		return true;
	}

	private function advanceGrowth(int $ticks) : void{
		if($this->growthTicks <= $ticks){
			$this->setBaby(false);
		}else{
			$this->growthTicks -= $ticks;
		}
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);
		if(!$this->isAlive()){
			return $hasUpdate;
		}

		if($this->isBaby()){
			$this->advanceGrowth($tickDiff);
		}elseif($this->getHealth() < $this->getMaxHealth()){
			$this->regenerationTicks += $tickDiff;
		}else{
			$this->regenerationTicks = 0;
		}

		$this->flightTicks -= $tickDiff;
		if($this->flightTicks <= 0){
			$this->flightTicks = self::FLIGHT_UPDATE_TICKS;
			$this->updateFlight();
			$this->regenerate();
		}
		return true;
	}

	private function regenerate() : void{
		if($this->regenerationTicks < self::FLIGHT_UPDATE_TICKS){
			return;
		}
		$world = $this->getWorld();
		$atCloudLevel = $world->getDimension() === Dimension::OVERWORLD && $this->location->y >= 187 && $this->location->y <= 196;
		if($this->regenerationTicks >= 600 || $atCloudLevel || (!$this->isUnderwater() && $world->isRainingAt($this->location))){
			$this->heal(new EntityRegainHealthEvent($this, 1, EntityRegainHealthEvent::CAUSE_REGEN));
			$this->regenerationTicks = 0;
		}
	}

	private function updateFlight() : void{
		if($this->isUnderwater()){
			$this->motion = new Vector3(0, 0.12, 0);
			return;
		}

		$target = $this->findFlightTarget();
		if($target instanceof Player && !$this->isBaby()){
			$this->home = $this->location->asVector3();
		}
		if($target !== null){
			$destination = $target->getEyePos();
			$stopDistance = $this->isBaby() ? 5 : 7;
		}else{
			$homeRadius = $this->isBaby() ? 32 : 64;
			if($this->flightTarget === null || $this->isCollided || $this->location->distanceSquared($this->flightTarget) < 1){
				if($this->location->distanceSquared($this->home) > $homeRadius ** 2){
					$this->flightTarget = $this->home;
				}else{
					$world = $this->getWorld();
					$candidate = $this->location->add(mt_rand(-8, 8), mt_rand(-2, 4), mt_rand(-8, 8));
					$candidate->y = max($world->getMinY(), min($world->getMaxY() - $this->size->getHeight(), $candidate->y));
					$this->flightTarget = $candidate->distanceSquared($this->home) <= $homeRadius ** 2 ? $candidate : $this->home;
				}
			}
			$destination = $this->flightTarget;
			$stopDistance = 1;
		}

		$direction = $destination->subtractVector($this->location);
		if($direction->lengthSquared() <= $stopDistance ** 2 || !$this->getWorld()->isInLoadedTerrain($destination)){
			$this->motion = Vector3::zero();
			return;
		}
		if($direction->x !== 0.0 || $direction->z !== 0.0){
			$this->setRotation(-rad2deg(atan2($direction->x, $direction->z)), 0);
		}
		$this->motion = $direction->normalize()->multiply($this->isBaby() ? 0.1 : 0.08);
	}

	private function findFlightTarget() : ?Living{
		$range = self::SEARCH_RADIUS;
		$nearby = $this->getWorld()->getNearbyEntities($this->boundingBox->expandedCopy($range, $range, $range), $this);
		$closest = null;
		$priority = 0;
		$distance = $range ** 2;
		foreach($nearby as $entity){
			if(!$entity instanceof Living || !$entity->isAlive() || $entity->isFlaggedForDespawn()){
				continue;
			}
			$newDistance = $entity->getPosition()->distanceSquared($this->location);
			if($newDistance > $range ** 2){
				continue;
			}
			if($entity instanceof Player){
				if($entity->isSpectator()){
					continue;
				}
				$item = $entity->getInventory()->getItemInHand();
				$tempted = $item instanceof Snowball || (!$this->isBaby() && $item instanceof Harness);
				$newPriority = $tempted ? 3 : ($this->isBaby() ? 2 : 0);
			}else{
				$newPriority = $this->isBaby() && self::canFollowMob($entity) ? 1 : 0;
			}
			if($newPriority > 0 && ($newPriority > $priority || ($newPriority === $priority && $newDistance < $distance))){
				$closest = $entity;
				$priority = $newPriority;
				$distance = $newDistance;
			}
		}
		return $closest;
	}

	private static function canFollowMob(Living $mob) : bool{
		$suitable = match($mob::getNetworkTypeId()){
			EntityIds::ARMADILLO, EntityIds::BEE, EntityIds::CAMEL, EntityIds::CAT, EntityIds::CHICKEN, EntityIds::COW,
			EntityIds::DONKEY, EntityIds::FOX, EntityIds::GOAT, EntityIds::HAPPY_GHAST, EntityIds::HORSE, EntityIds::LLAMA,
			EntityIds::MULE, EntityIds::OCELOT, EntityIds::PANDA, EntityIds::PARROT, EntityIds::PIG,
			EntityIds::POLAR_BEAR, EntityIds::RABBIT, EntityIds::SHEEP, EntityIds::SKELETON_HORSE, EntityIds::SNIFFER,
			EntityIds::STRIDER, EntityIds::VILLAGER, EntityIds::VILLAGER_V2, EntityIds::WOLF => true,
			default => false
		};
		return $suitable && (!$mob instanceof Ageable || !$mob->isBaby()) && !$mob->isUnderwater();
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setGenericFlag(EntityMetadataFlags::BABY, $this->isBaby());
	}
}
