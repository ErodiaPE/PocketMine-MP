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

namespace pocketmine\entity\effect;

use pocketmine\block\BaseFire;
use pocketmine\block\Lava;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use function in_array;
use function max;
use function min;

final class FreezingEffect extends Effect{
	private const FREEZE_TICKS = 140;
	private const DAMAGE_INTERVAL = 40;

	/** @var \WeakMap<Living, array{int, int}>|null */
	private ?\WeakMap $exposure = null;

	public function getApplyInterval(EffectInstance $instance) : int{
		return 1;
	}

	public function applyEffect(Living $entity, EffectInstance $instance, float $potency = 1.0, ?Entity $source = null) : void{
		$exposure = $this->exposure ??= new \WeakMap();
		[$previousTicks, $damageTicks] = $exposure[$entity] ?? [0, 0];
		$ticks = $this->canFreeze($entity) ? min(self::FREEZE_TICKS, $previousTicks + 1) : max(0, $previousTicks - 2);

		if($ticks !== $previousTicks){
			$this->updateStrength($entity, $previousTicks, $ticks);
		}

		$damageTicks = min(self::DAMAGE_INTERVAL, $damageTicks + 1);
		$damage = $ticks === self::FREEZE_TICKS && $damageTicks >= self::DAMAGE_INTERVAL;
		$exposure[$entity] = [$ticks, $damage ? 0 : $damageTicks];

		if($damage){
			$amount = match($entity::getNetworkTypeId()){
				EntityIds::BLAZE, EntityIds::MAGMA_CUBE, EntityIds::STRIDER => 7.5,
				default => 1.5
			};
			$entity->attack(new EntityDamageEvent($entity, EntityDamageEvent::CAUSE_FREEZING, $amount));
		}
	}

	public function remove(Living $entity, EffectInstance $instance) : void{
		if(isset($this->exposure[$entity])){
			[$ticks] = $this->exposure[$entity];
			if($ticks > 0){
				$this->updateStrength($entity, $ticks, 0);
			}
			unset($this->exposure[$entity]);
		}
	}

	public function refresh(Living $entity, EffectInstance $oldEffect, EffectInstance $newEffect) : void{
		// Refreshing the timer does not thaw the entity.
	}

	private function updateStrength(Living $entity, int $previousTicks, int $newTicks) : void{
		$strength = $newTicks / self::FREEZE_TICKS;
		$oldMultiplier = 1 - $previousTicks / (2 * self::FREEZE_TICKS);
		$entity->applyMovementSpeedModifier((1 - $strength / 2) / $oldMultiplier);
		$entity->getNetworkProperties()->setFloat(EntityMetadataProperties::FREEZING_EFFECT_STRENGTH, $strength);
	}

	private function canFreeze(Living $entity) : bool{
		if(in_array($entity::getNetworkTypeId(), [
			EntityIds::DROWNED, EntityIds::ENDER_DRAGON, EntityIds::FROSTBITE, EntityIds::HUSK,
			EntityIds::POLAR_BEAR, EntityIds::SKELETON, EntityIds::SNOW_GOLEM, EntityIds::STRAY,
			EntityIds::WITHER, EntityIds::ZOMBIE
		], true)){
			return false;
		}

		if($entity->getArmorInventory()->hasLeatherArmor()){
			return false;
		}

		$position = $entity->getPosition();
		$block = $position->getWorld()->getBlock($position);
		return !$block instanceof BaseFire && !$block instanceof Lava;
	}
}
