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

use PHPUnit\Framework\TestCase;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\Durable;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\VanillaItems;
use pocketmine\world\sound\Sound;

final class MendingTest extends TestCase{

	/**
	 * @return array<string, array{int, int, int, int}>
	 */
	public static function repairProvider() : array{
		return [
			"one durability point" => [1, 7, 0, 7],
			"three durability points" => [3, 7, 0, 6],
			"insufficient XP to fully repair" => [20, 3, 14, 0],
			"undamaged item" => [0, 7, 0, 7],
		];
	}

	/**
	 * @dataProvider repairProvider
	 */
	public function testRepairCost(int $damage, int $xp, int $remainingDamage, int $remainingXp) : void{
		$human = MendingTestHuman::create();
		$sword = VanillaItems::DIAMOND_SWORD();
		$sword->setDamage($damage);
		$sword->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MENDING(), 1));
		$human->getInventory()->setItemInHand($sword);

		$manager = $human->getXpManager();
		$manager->onPickupXp($xp);

		$held = $human->getInventory()->getItemInHand();
		self::assertInstanceOf(Durable::class, $held);
		self::assertSame($remainingDamage, $held->getDamage());
		self::assertSame($remainingXp, $manager->getCurrentTotalXp());
	}

	public function testBundleRepairsSeveralItemsAndCreditsRemainder() : void{
		$human = MendingTestHuman::create();
		$sword = VanillaItems::DIAMOND_SWORD()->setDamage(10);
		$shield = VanillaItems::SHIELD()->setDamage(20);
		foreach([$sword, $shield] as $item){
			$item->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MENDING(), 1));
		}
		$human->getInventory()->setItemInHand($sword);
		$human->getOffHandInventory()->setItemInHand($shield);
		$manager = $human->getXpManager();
		$manager->onPickupXp(50);
		self::assertSame(35, $manager->getCurrentTotalXp());
		self::assertTrue($human->getInventory()->getItemInHand()->equalsExact($sword->setDamage(0)));
		self::assertTrue($human->getOffHandInventory()->getItemInHand()->equalsExact($shield->setDamage(0)));
		self::assertFalse($manager->canPickupXp());
		$manager->tick();
		self::assertTrue($manager->canPickupXp());
	}

	public function testMendingRepairsShieldInOffHand() : void{
		$human = MendingTestHuman::create();
		$shield = VanillaItems::SHIELD();
		$shield->setDamage(10);
		$shield->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MENDING(), 1));
		$human->getOffHandInventory()->setItemInHand($shield);
		$human->getInventory()->setItemInHand($sword = VanillaItems::IRON_SWORD());

		$human->getXpManager()->onPickupXp(3);

		self::assertTrue($human->getOffHandInventory()->getItemInHand()->equalsExact($shield->setDamage(4)));
		self::assertTrue($human->getInventory()->getItemInHand()->equalsExact($sword));
		self::assertSame(0, $human->getXpManager()->getCurrentTotalXp());
	}

	public function testIntactEquipmentDoesNotTakeTheRepair() : void{
		$human = MendingTestHuman::create();
		$helmet = VanillaItems::DIAMOND_HELMET();
		$helmet->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MENDING(), 1));
		$chestplate = VanillaItems::DIAMOND_CHESTPLATE();
		$chestplate->addEnchantment(new EnchantmentInstance(VanillaEnchantments::MENDING(), 1));
		$chestplate->setDamage(20);
		$inventory = $human->getArmorInventory();
		$inventory->setHelmet($helmet);
		$inventory->setChestplate($chestplate);

		$manager = $human->getXpManager();
		$manager->onPickupXp(3);

		$equipped = $inventory->getChestplate();
		self::assertInstanceOf(Durable::class, $equipped);
		self::assertSame(14, $equipped->getDamage());
		self::assertSame(0, $manager->getCurrentTotalXp());
	}
}

final class MendingTestHuman extends Human{

	public static function create() : self{
		$human = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$human->attributeMap = new AttributeMap();
		$human->inventory = new PlayerInventory($human);
		$human->offHandInventory = new PlayerOffHandInventory($human);
		$human->armorInventory = new ArmorInventory($human);
		$human->xpManager = new ExperienceManager($human);
		return $human;
	}

	public function broadcastSound(Sound $sound, ?array $targets = null) : void{}

	public function __destruct(){}
}
