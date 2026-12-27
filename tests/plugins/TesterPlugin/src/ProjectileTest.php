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

use pocketmine\entity\EntityFactory;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\Arrow;
use pocketmine\entity\Zombie;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\math\Vector3;

final class ProjectileTest extends Test{
	private bool $damageSeen = false;

	public function __construct(private Main $plugin){
		parent::__construct($plugin->getLogger(), "Arrow impacts", "Check projectile damage, knockback and combustion after plugin intervention");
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
		$this->setResult(self::RESULT_OK);
	}

	private function checkImpact(string $case, Arrow $arrow, Zombie $target) : void{
		$this->damageSeen = false;
		if($case === "strongerDuringCooldown"){
			$target->attack(new EntityDamageEvent($target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 5));
		}
		$before = new Vector3(0.6, 0.2, 0.4);
		$target->setMotion($before);
		$arrow->setCritical($case === "cancel");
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
		if($target->getHealth() !== ($blocked ? 20.0 : 9.0) || $target->isOnFire() === $blocked){
			throw new TestFailedException("Unexpected damage or fire for $case");
		}
		$expected = $case === "accept" ? new Vector3(0.3, 0.4, 1.2) : $before;
		if($target->getMotion()->distanceSquared($expected) > 1.0e-10){
			throw new TestFailedException("Unexpected knockback for $case");
		}
	}
}
