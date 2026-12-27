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

namespace pocketmine\entity\projectile;

use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\object\EndCrystal;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\inventory\Hand;
use pocketmine\item\Trident as TridentItem;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\ServerProperties;
use pocketmine\world\sound\TridentRiptideSound;
use pocketmine\world\World;

/** @internal */
final class RiptideAttack{
	private const DURATION_TICKS = 20;
	private const SPLASH_HORIZONTAL_RADIUS = 4.125;
	private const SPLASH_VERTICAL_RADIUS = 2.125;

	/** @var \WeakMap<Player, self>|null */
	private static ?\WeakMap $active = null;

	private int $ticksRemaining = self::DURATION_TICKS;

	private function __construct(
		private World $world,
		private TridentItem $trident,
		private Hand $hand,
		private int $slot
	){}

	public static function start(Player $player, TridentItem $trident, int $level) : bool{
		$world = $player->getWorld();
		$hand = $player->getInteractionHand();
		$slot = $hand->getInventory($player)->getHeldItemIndex();
		$motion = $player->getDirectionVector()->multiply(0.75 * ($level + 1));
		if(!$player->setMotion($motion) || !$player->isAlive() || $player->getWorld() !== $world){
			return false;
		}

		self::$active ??= new \WeakMap();
		self::$active[$player] = new self($world, clone $trident, $hand, $slot);
		$world->addSound($player->getPosition(), new TridentRiptideSound($level));
		return true;
	}

	public static function isActive(Player $player) : bool{
		return isset(self::$active[$player]) && self::$active[$player]->world === $player->getWorld() &&
			$player->isAlive() && !$player->isSpectator();
	}

	public static function tick(Player $player, int $tickDiff) : void{
		$attack = self::$active[$player] ?? null;
		if($attack !== null && (!self::isActive($player) || ($attack->ticksRemaining -= $tickDiff) <= 0)){
			unset(self::$active[$player]);
		}
	}

	public static function checkMovement(Player $player, Location $from, Location $to) : void{
		$attack = self::$active[$player] ?? null;
		if($attack === null || !self::isActive($player) || $from->getWorld() !== $to->getWorld()){
			return;
		}

		if($player->hasFiniteResources() && !$attack->hand->getInventory($player)->getItem($attack->slot)->equalsExact($attack->trident)){
			unset(self::$active[$player]);
			return;
		}

		$delta = $to->subtractVector($from);
		if($delta->lengthSquared() < 0.0001){
			return;
		}
		$pvp = $player->getServer()->getConfigGroup()->getConfigBool(ServerProperties::PVP);
		$impact = self::findImpact($player, $from, $to, $delta, $pvp);
		if($impact === null){
			return;
		}
		unset(self::$active[$player]);

		$player->setMotion(Vector3::zero());
		if(!$player->isAlive() || $player->getWorld() !== $attack->world){
			return;
		}

		$hx = self::SPLASH_HORIZONTAL_RADIUS;
		$hy = self::SPLASH_VERTICAL_RADIUS;
		$splash = new AxisAlignedBB($impact->x - $hx, $impact->y - $hy, $impact->z - $hx, $impact->x + $hx, $impact->y + $hy, $impact->z + $hx);
		$critical = $delta->y < 0 && !$player->isOnGround() && $player->getFallDistance() > 0;
		$damaged = false;
		foreach($attack->world->getNearbyEntities($splash, $player) as $target){
			if(!self::canHit($target, $pvp) || $target->getWorld() !== $attack->world){
				continue;
			}
			$bonus = TridentItem::getImpalingDamage($attack->trident, $target);
			$event = new EntityDamageByEntityEvent($player, $target, EntityDamageEvent::CAUSE_PROJECTILE, Trident::THROW_DAMAGE, [
				EntityDamageEvent::MODIFIER_WEAPON_ENCHANTMENTS => $bonus
			], hand: $attack->hand);
			if($critical){
				$event->setModifier((Trident::THROW_DAMAGE + $bonus) / 2, EntityDamageEvent::MODIFIER_CRITICAL);
			}
			$target->attack($event);
			$damaged = $damaged || !$event->isCancelled();
			if(!$player->isAlive() || $player->getWorld() !== $attack->world){
				return;
			}
		}

		if($damaged && $player->hasFiniteResources()){
			$inventory = $attack->hand->getInventory($player);
			$item = $inventory->getItem($attack->slot);
			if($item instanceof TridentItem && $item->equalsExact($attack->trident)){
				$item->applyDamage(1);
				$inventory->setItem($attack->slot, $item);
			}
		}
	}

	private static function findImpact(Player $player, Location $from, Location $to, Vector3 $delta, bool $pvp) : ?Vector3{
		$playerBox = $player->getBoundingBox();
		$sweep = $playerBox->addCoord(-$delta->x, -$delta->y, -$delta->z);
		$halfWidth = ($playerBox->maxX - $playerBox->minX) / 2;
		$halfHeight = ($playerBox->maxY - $playerBox->minY) / 2;
		$start = $from->add(0, $halfHeight, 0);
		$end = $to->add(0, $halfHeight, 0);

		$nearest = null;
		$nearestDistance = $delta->lengthSquared();
		foreach($from->getWorld()->getNearbyEntities($sweep, $player) as $target){
			if(!self::canHit($target, $pvp)){
				continue;
			}
			$hitBox = $target->getBoundingBox()->expandedCopy($halfWidth, $halfHeight, $halfWidth);
			if($hitBox->isVectorInside($start)){
				return $start;
			}
			$hit = $hitBox->calculateIntercept($start, $end);
			if($hit !== null && ($distance = $start->distanceSquared($hit->hitVector)) <= $nearestDistance){
				$nearest = $hit->hitVector;
				$nearestDistance = $distance;
			}
		}
		return $nearest;
	}

	private static function canHit(Entity $target, bool $pvp) : bool{
		return ($target instanceof Living || $target instanceof EndCrystal) &&
			!$target->isClosed() && !$target->isFlaggedForDespawn() && $target->isAlive() && $target->canBeCollidedWith() &&
			(!$target instanceof Player || $pvp);
	}
}
