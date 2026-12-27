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

namespace pmmp\TesterPlugin;

use pocketmine\data\bedrock\BiomeIds;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow;
use pocketmine\entity\projectile\Trident;
use pocketmine\entity\Zombie;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\PotionType;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;

final class ProjectileTest extends Test{
	private bool $damageSeen = false;

	public function __construct(private Main $plugin){
		parent::__construct($plugin->getLogger(), "Projectile impacts", "Check projectile damage, enchantments and plugin intervention");
	}

	public function run() : void{
		$world = $this->plugin->getServer()->getWorldManager()->getDefaultWorld() ?? throw new TestFailedException("Missing default world");
		$spawn = $world->getSpawnLocation();
		$world->getOrLoadChunkAtPosition($spawn);
		$start = new Location(($spawn->getFloorX() & ~15) + 8, $world->getMaxY() - 4, ($spawn->getFloorZ() & ~15) + 8, $world, 0, 0);

		$arrow = new Arrow($start, null, false);
		try{
			$arrow->setBaseDamage(3.5);
			$arrow->setMotion(new Vector3(0, 0, 3));
			$arrow->setPunchKnockback(1);
			$arrow->setOnFire(5);
			$nbt = $arrow->saveNBT();
		}finally{
			$arrow->close();
		}

		foreach(["cancel", "shield", "zero", "accept", "strongerDuringCooldown"] as $case){
			$restored = EntityFactory::getInstance()->createFromData($world, $nbt);
			if(!$restored instanceof Arrow){
				throw new TestFailedException("Failed to restore arrow");
			}
			$target = new Zombie(Location::fromObject($start->add(0.3, -1, 2), $world));
			try{
				$this->checkImpact($case, $restored, $target);
			}finally{
				$restored->close();
				$target->close();
			}
		}
		$this->checkPiercing($start);
		$this->checkTrident($start);
		$this->setResult(self::RESULT_OK);
	}

	private function checkPiercing(Location $start) : void{
		$world = $start->getWorld();
		$arrow = new Arrow($start, null, false);
		$arrow->setPiercingLevel(1);
		$arrow->setPotionType(PotionType::SLOWNESS);
		$arrow->setMotion(new Vector3(0, 0, 5));
		$targets = [];
		try{
			// Reverse insertion order so a projectile cannot rely on the world's entity iteration order.
			foreach([4, 3, 2] as $z){
				$targets[$z] = new Zombie(Location::fromObject($start->add(0.3, -1, $z), $world));
			}
			$arrow->onUpdate($this->plugin->getServer()->getTick() + 1);
			if(!$arrow->isFlaggedForDespawn() || $targets[2]->getHealth() >= 20 || $targets[3]->getHealth() >= 20 || $targets[4]->getHealth() !== 20.0){
				throw new TestFailedException("Piercing I should only damage the nearest two targets");
			}
			foreach($targets as $offset => $target){
				$duration = $target->getEffects()->get(VanillaEffects::SLOWNESS())?->getDuration();
				if($duration !== ($offset === 4 ? null : 225)){
					throw new TestFailedException("Tipped arrows should affect every pierced target for one eighth of the potion duration");
				}
			}
		}finally{
			$arrow->close();
			foreach($targets as $target){
				$target->close();
			}
		}
	}

	private function checkTrident(Location $start) : void{
		$world = $start->getWorld();
		$pos = $start->add(0.3, -1, 2);
		$x = $pos->getFloorX();
		$y = $pos->getFloorY();
		$z = $pos->getFloorZ();
		$biome = $world->getBiomeId($x, $y, $z);
		$rain = $world->isRaining();
		$thunder = $world->isThundering();
		$item = VanillaItems::TRIDENT();
		$item->addEnchantment(new EnchantmentInstance(VanillaEnchantments::IMPALING(), 2));
		$item->addEnchantment(new EnchantmentInstance(VanillaEnchantments::CHANNELING(), 1));
		try{
			$world->setBiomeId($x, $y, $z, BiomeIds::PLAINS);
			foreach([[false, false], [true, false], [true, true]] as [$raining, $thundering]){
				$world->setWeather($raining, $thundering);
				$target = new Zombie(Location::fromObject($pos, $world));
				$nearby = new Zombie(Location::fromObject($pos->add(2, 0, 0), $world));
				$trident = new Trident($start, $item, null);
				try{
					$trident->setMotion(new Vector3(0, 0, 3));
					$trident->onUpdate($this->plugin->getServer()->getTick() + 1);
					if($target->getHealth() !== ($raining ? 7.0 : 12.0)){
						throw new TestFailedException("Impaling II should add five damage only in rain");
					}
					if($nearby->getHealth() !== ($thundering ? 15.0 : 20.0)){
						throw new TestFailedException("Channeling should strike nearby entities only in a thunderstorm");
					}
				}finally{
					$trident->close();
					$target->close();
					$nearby->close();
				}
			}
		}finally{
			$world->setBiomeId($x, $y, $z, $biome);
			$world->setWeather($rain, $thunder);
		}
	}

	private function checkImpact(string $case, Arrow $arrow, Zombie $target) : void{
		$this->damageSeen = false;
		if($case === "strongerDuringCooldown"){
			$target->attack(new EntityDamageEvent($target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 5));
		}
		$before = new Vector3(0.6, 0.2, 0.4);
		$target->setMotion($before);
		$arrow->setCritical($case === "cancel");
		$arrow->setPotionType(PotionType::SLOWNESS);
		$listener = $this->plugin->getServer()->getPluginManager()->registerEvent(EntityDamageByEntityEvent::class, function(EntityDamageByEntityEvent $event) use ($case, $target, $arrow) : void{
			if($event->getEntity() !== $target){
				return;
			}
			$this->damageSeen = true;
			if($event->getKnockBack() !== 1.0 || $arrow->isCritical() !== ($case === "cancel")){
				throw new TestFailedException("Punch or critical state missing during damage");
			}
			if($case === "strongerDuringCooldown" && $event->getFinalDamage() !== 6.0){
				throw new TestFailedException("A stronger arrow should only deal the difference");
			}
			if($case === "cancel"){
				$event->cancel();
			}elseif($case === "shield"){
				$event->setModifier(-$event->getFinalDamage(), EntityDamageEvent::MODIFIER_SHIELD);
			}elseif($case === "zero"){
				$event->setKnockBack(0);
			}
		}, EventPriority::NORMAL, $this->plugin);
		try{
			$arrow->onUpdate($this->plugin->getServer()->getTick() + 1);
		}finally{
			HandlerListManager::global()->unregisterAll($listener);
		}

		if(!$this->damageSeen || !$arrow->isFlaggedForDespawn() || $arrow->isCritical()){
			throw new TestFailedException("Unexpected collision state for $case");
		}
		$blocked = $case === "cancel" || $case === "shield";
		if($target->getEffects()->has(VanillaEffects::SLOWNESS()) === $blocked){
			throw new TestFailedException("Unexpected tipped arrow effect for $case");
		}
		if($target->getHealth() !== ($blocked ? 20.0 : 9.0) || $target->isOnFire() === $blocked){
			throw new TestFailedException("Unexpected damage or fire for $case");
		}
		$expected = $case === "accept" ? new Vector3(0.3, 0.4, 1.2) : $before;
		if($target->getMotion()->distanceSquared($expected) > 1.0e-10){
			throw new TestFailedException("Unexpected knockback for $case");
		}
	}
}
