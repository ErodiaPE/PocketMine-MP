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

namespace pocketmine\item;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\object\FireworkRocket as RocketEntity;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\Vector3;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class ElytraTest extends TestCase{

	public function testQuickEquipExchangesOnceAndHonoursBinding() : void{
		$player = ElytraTestPlayer::create();
		$wings = VanillaItems::ELYTRA();
		$player->getInventory()->setItemInHand($wings);
		$chest = VanillaItems::DIAMOND_CHESTPLATE();
		$player->getArmorInventory()->setChestplate($chest);
		$returned = [];
		self::assertSame(ItemUseResult::SUCCESS, $wings->onClickAir($player, Vector3::zero(), $returned));
		self::assertSame(ItemUseResult::FAIL, $wings->onClickAir($player, Vector3::zero(), $returned));
		self::assertTrue($player->getInventory()->getItemInHand()->equalsExact($chest));
		self::assertTrue($player->getArmorInventory()->getChestplate()->equalsExact($wings));
		$chest->addEnchantment(new EnchantmentInstance(VanillaEnchantments::BINDING()));
		$player->getArmorInventory()->setChestplate($chest);
		$player->getInventory()->setItemInHand($wings);
		self::assertSame(ItemUseResult::FAIL, $wings->onClickAir($player, Vector3::zero(), $returned));
		self::assertTrue($player->getInventory()->getItemInHand()->equalsExact($wings));
		self::assertTrue($player->getArmorInventory()->getChestplate()->equalsExact($chest));
		self::assertSame([], $returned);
	}

	public function testFlightRequiresWingsAndStopsOnLandingOrRemoval() : void{
		$player = ElytraTestPlayer::create();
		self::assertFalse($player->toggleGlide(true));
		$player->getArmorInventory()->setChestplate(VanillaItems::ELYTRA());
		$player->onGround = true;
		self::assertFalse($player->toggleGlide(true));
		$player->onGround = false;
		self::assertTrue($player->toggleGlide(true));
		$player->onGround = true;
		$player->tickFlight(1);
		self::assertFalse($player->isGliding());
		$player->onGround = false;
		self::assertTrue($player->toggleGlide(true));
		$player->getArmorInventory()->clearAll();
		$player->tickFlight(1);
		self::assertFalse($player->isGliding());
	}

	public function testWearStopsAtLastDurabilityPoint() : void{
		$player = ElytraTestPlayer::create();
		$player->getArmorInventory()->setChestplate(VanillaItems::ELYTRA()->setDamage(429));
		self::assertTrue($player->toggleGlide(true));
		$player->tickFlight(19);
		$chest = $player->getArmorInventory()->getChestplate();
		self::assertInstanceOf(Elytra::class, $chest);
		self::assertSame(429, $chest->getDamage());
		$player->tickFlight(1);
		$chest = $player->getArmorInventory()->getChestplate();
		self::assertInstanceOf(Elytra::class, $chest);
		self::assertSame(430, $chest->getDamage());
		$player->tickFlight(100);
		$wings = $player->getArmorInventory()->getChestplate();
		self::assertInstanceOf(Elytra::class, $wings);
		self::assertSame(431, $wings->getDamage());
		self::assertSame(1, $wings->getCount());
		self::assertFalse($player->isGliding());
		self::assertFalse($player->toggleGlide(true));
		$player->getArmorInventory()->setChestplate(VanillaItems::ELYTRA()->setUnbreakable());
		self::assertTrue($player->toggleGlide(true));
		$player->tickFlight(100);
		$chest = $player->getArmorInventory()->getChestplate();
		self::assertInstanceOf(Elytra::class, $chest);
		self::assertSame(0, $chest->getDamage());
	}

	public function testRestartingFlightDoesNotAvoidWear() : void{
		$player = ElytraTestPlayer::create();
		$player->getArmorInventory()->setChestplate(VanillaItems::ELYTRA());
		for($i = 0; $i < 20; ++$i){
			self::assertTrue($player->toggleGlide(true));
			$player->tickFlight(19);
			self::assertTrue($player->toggleGlide(false));
		}
		$wings = $player->getArmorInventory()->getChestplate();
		self::assertInstanceOf(Elytra::class, $wings);
		self::assertSame(19, $wings->getDamage());
	}

	public function testRocketFollowsLookDirectionAndCannotStackOrSurviveLanding() : void{
		Timings::init();
		$world = self::createMock(World::class);
		$world->method("getServer")->willReturn(self::createStub(Server::class));
		$world->method("isLoaded")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$player = ElytraTestPlayer::create($world);
		$world->method("getEntity")->willReturn($player);
		$rockets = [];
		$world->method("addEntity")->willReturnCallback(static function(Entity $entity) use (&$rockets) : void{
			if($entity instanceof RocketEntity){
				$rockets[] = $entity;
			}
		});
		$player->getArmorInventory()->setChestplate(VanillaItems::ELYTRA());
		$item = VanillaItems::FIREWORK_ROCKET()->setCount(3);
		$player->getInventory()->setItemInHand($item);
		$returned = [];
		self::assertSame(ItemUseResult::FAIL, $item->onClickAir($player, Vector3::zero(), $returned));
		self::assertTrue($player->toggleGlide(true));
		try{
			self::assertSame(ItemUseResult::SUCCESS, $item->onClickAir($player, Vector3::zero(), $returned));
			self::assertSame(2, $item->getCount());
			$player->getInventory()->setItemInHand($item);
			self::assertSame(ItemUseResult::FAIL, $item->onClickAir($player, Vector3::zero(), $returned));
			self::assertSame(2, $item->getCount());
			$rocket = $rockets[0];
			$tick = new \ReflectionMethod(RocketEntity::class, "entityBaseTick");
			$tick->invoke($rocket, 1);
			self::assertGreaterThan(0, $player->getMotion()->z);
			$player->setRotation(90, 0);
			$tick->invoke($rocket, 1);
			self::assertLessThan(0, $player->getMotion()->x);
			self::assertLessThanOrEqual(1.7, $player->getMotion()->length());
			$player->onGround = true;
			$player->tickFlight(1);
			self::assertTrue($rocket->isFlaggedForDespawn());
		}finally{
			foreach($rockets as $rocket){
				$rocket->close();
			}
		}
	}
}

final class ElytraTestPlayer extends Player{
	public static function create(?World $world = null) : self{
		$player = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$player->gamemode = GameMode::SURVIVAL;
		$player->inventory = new PlayerInventory($player);
		$player->armorInventory = new ArmorInventory($player);
		$player->location = new Location(0, 64, 0, $world, 0, 0);
		$player->id = 42;
		$player->onGround = false;
		return $player;
	}

	public function isUnderwater() : bool{ return false; }

	public function tickFlight(int $ticks) : void{
		(new \ReflectionMethod(Player::class, "tickGliding"))->invoke($this, $ticks);
	}

	public function setMotion(Vector3 $motion) : bool{
		$this->motion = $motion;
		return true;
	}

	public function __destruct(){}
}
