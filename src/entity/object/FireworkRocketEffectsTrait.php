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

namespace pocketmine\entity\object;

use pocketmine\entity\animation\FireworkParticlesAnimation;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\FireworkRocket as FireworkItem;
use pocketmine\item\FireworkRocketExplosion;
use pocketmine\math\VoxelRayTrace;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\world\sound\FireworkCrackleSound;
use function count;
use function sqrt;

/**
 * @internal
 * @phpstan-require-extends Entity
 */
trait FireworkRocketEffectsTrait{

	/** @param FireworkRocketExplosion[] $explosions */
	private function explodeFirework(array $explosions) : void{
		if(($explosionCount = count($explosions)) === 0){
			return;
		}

		$this->broadcastAnimation(new FireworkParticlesAnimation($this));
		foreach($explosions as $explosion){
			$this->broadcastSound($explosion->getType()->getExplosionSound());
			if($explosion->willTwinkle()){
				$this->broadcastSound(new FireworkCrackleSound());
			}
		}

		$force = ($explosionCount * 2) + 5;
		$world = $this->getWorld();
		$location = $this->getPosition();
		foreach($world->getNearbyEntities($this->getBoundingBox()->expandedCopy(5, 5, 5), $this) as $entity){
			if(!$entity instanceof Living || !$entity->canBeCollidedWith() || !$this->canHitFireworkTarget($entity)){
				continue;
			}

			$position = $entity->getPosition();
			$distance = $position->distanceSquared($location);
			if($distance > 25){
				continue;
			}

			// Cast two rays, one to the entity's feet and one to halfway up its body.
			$height = $entity->getBoundingBox()->getYLength();
			for($i = 0; $i < 2; $i++){
				$target = $position->add(0, 0.5 * $i * $height, 0);
				foreach(VoxelRayTrace::betweenPoints($location, $target) as $blockPos){
					if($world->getBlock($blockPos)->calculateIntercept($location, $target) !== null){
						continue 2;
					}
				}

				$damage = $force * sqrt((5 - sqrt($distance)) / 5);
				$entity->attack($this->createFireworkDamageEvent($entity, $damage));
				break;
			}
		}
	}

	protected function createFireworkDamageEvent(Living $target, float $damage) : EntityDamageByEntityEvent{
		return new EntityDamageByEntityEvent($this, $target, EntityDamageEvent::CAUSE_ENTITY_EXPLOSION, $damage);
	}

	protected function canHitFireworkTarget(Living $target) : bool{
		return $this->canCollideWith($target);
	}

	/** @param FireworkRocketExplosion[] $explosions */
	private function syncFireworkProperties(EntityMetadataCollection $properties, array $explosions) : void{
		$explosionTags = new ListTag();
		foreach($explosions as $explosion){
			$explosionTags->push($explosion->toCompoundTag());
		}
		$fireworksData = CompoundTag::create()
			->setTag(FireworkItem::TAG_FIREWORK_DATA, CompoundTag::create()
				->setTag(FireworkItem::TAG_EXPLOSIONS, $explosionTags)
			);
		$properties->setCompoundTag(EntityMetadataProperties::FIREWORK_ITEM, new CacheableNbt($fireworksData));
	}
}
