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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\InventoryTransaction;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\Vector3;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\world\sound\Sound;

final class BindingTest extends TestCase{

	private static function cursedHelmet() : Armor{
		$helmet = VanillaItems::DIAMOND_HELMET();
		$helmet->addEnchantment(new EnchantmentInstance(VanillaEnchantments::BINDING(), 1));
		return $helmet;
	}

	/** @return iterable<string, array{GameMode, bool}> */
	public static function slotChanges() : iterable{
		yield "survival removal" => [GameMode::SURVIVAL, false];
		yield "survival swap" => [GameMode::SURVIVAL, true];
		yield "creative removal" => [GameMode::CREATIVE, false];
		yield "creative swap" => [GameMode::CREATIVE, true];
	}

	#[DataProvider("slotChanges")]
	public function testChangingEquippedHelmet(GameMode $gamemode, bool $swap) : void{
		$player = BindingTestPlayer::create($gamemode);
		$helmet = self::cursedHelmet();
		$replacement = $swap ? VanillaItems::IRON_HELMET() : VanillaItems::AIR();
		$armor = $player->getArmorInventory();
		$inventory = $player->getInventory();
		$armor->setHelmet($helmet);
		$inventory->setItemInHand($replacement);
		$transaction = new InventoryTransaction($player, [
			new SlotChangeAction($armor, ArmorInventory::SLOT_HEAD, $helmet, $replacement),
			new SlotChangeAction($inventory, 0, $replacement, $helmet)
		]);

		if($gamemode === GameMode::SURVIVAL){
			try{
				$transaction->execute();
				self::fail("A player in survival removed equipped armor with Curse of Binding");
			}catch(TransactionValidationException $e){
				self::assertStringContainsString("Curse of Binding", $e->getMessage());
			}
			self::assertTrue($armor->getHelmet()->equalsExact($helmet));
			self::assertTrue($inventory->getItemInHand()->equalsExact($replacement));
		}else{
			$transaction->execute();
			self::assertTrue($armor->getHelmet()->equalsExact($replacement));
			self::assertTrue($inventory->getItemInHand()->equalsExact($helmet));
		}
	}

	public function testCursedHelmetCanBeMovedAndEquippedInSurvival() : void{
		$player = BindingTestPlayer::create(GameMode::SURVIVAL);
		$helmet = self::cursedHelmet();
		$air = VanillaItems::AIR();
		$armor = $player->getArmorInventory();
		$inventory = $player->getInventory();
		$inventory->setItemInHand($helmet);
		(new InventoryTransaction($player, [
			new SlotChangeAction($inventory, 0, $helmet, $air),
			new SlotChangeAction($inventory, 1, $air, $helmet)
		]))->execute();
		self::assertTrue($inventory->getItemInHand()->isNull());
		self::assertTrue($inventory->getItem(1)->equalsExact($helmet));

		(new InventoryTransaction($player, [
			new SlotChangeAction($inventory, 1, $helmet, $air),
			new SlotChangeAction($armor, ArmorInventory::SLOT_HEAD, $air, $helmet)
		]))->execute();
		self::assertTrue($inventory->getItem(1)->isNull());
		self::assertTrue($armor->getHelmet()->equalsExact($helmet));
	}

	/** @return iterable<string, array{int}> */
	public static function nonChestSlots() : iterable{
		yield "head" => [ArmorInventory::SLOT_HEAD];
		yield "legs" => [ArmorInventory::SLOT_LEGS];
		yield "feet" => [ArmorInventory::SLOT_FEET];
	}

	#[DataProvider("nonChestSlots")]
	public function testElytraCannotBeEquippedOutsideTheChestSlot(int $slot) : void{
		$player = BindingTestPlayer::create(GameMode::SURVIVAL);
		$armor = $player->getArmorInventory();
		$action = new SlotChangeAction($armor, $slot, VanillaItems::AIR(), VanillaItems::ELYTRA());

		$this->expectException(TransactionValidationException::class);
		$this->expectExceptionMessage("Elytra must be equipped in the chest slot");
		$action->validate($player);
	}

	public function testCursedElytraCanBeEquippedInChestButCannotBeRemovedInSurvival() : void{
		$player = BindingTestPlayer::create(GameMode::SURVIVAL);
		$elytra = VanillaItems::ELYTRA();
		$elytra->addEnchantment(new EnchantmentInstance(VanillaEnchantments::BINDING(), 1));
		$air = VanillaItems::AIR();
		$armor = $player->getArmorInventory();
		$inventory = $player->getInventory();
		$inventory->setItemInHand($elytra);

		(new InventoryTransaction($player, [
			new SlotChangeAction($inventory, 0, $elytra, $air),
			new SlotChangeAction($armor, ArmorInventory::SLOT_CHEST, $air, $elytra)
		]))->execute();
		self::assertTrue($armor->getChestplate()->equalsExact($elytra));
		self::assertTrue($inventory->getItemInHand()->isNull());

		try{
			(new InventoryTransaction($player, [
				new SlotChangeAction($armor, ArmorInventory::SLOT_CHEST, $elytra, $air),
				new SlotChangeAction($inventory, 0, $air, $elytra)
			]))->execute();
			self::fail("A player in survival removed equipped elytra with Curse of Binding");
		}catch(TransactionValidationException $e){
			self::assertStringContainsString("Curse of Binding", $e->getMessage());
		}
		self::assertTrue($armor->getChestplate()->equalsExact($elytra));
		self::assertTrue($inventory->getItemInHand()->isNull());
	}

	/** @return iterable<string, array{GameMode, ItemUseResult}> */
	public static function quickSwaps() : iterable{
		yield "survival" => [GameMode::SURVIVAL, ItemUseResult::FAIL];
		yield "creative" => [GameMode::CREATIVE, ItemUseResult::SUCCESS];
	}

	#[DataProvider("quickSwaps")]
	public function testQuickSwappingCursedHelmet(GameMode $gamemode, ItemUseResult $expected) : void{
		$player = BindingTestPlayer::create($gamemode);
		$helmet = self::cursedHelmet();
		$replacement = VanillaItems::IRON_HELMET();
		$player->getArmorInventory()->setHelmet($helmet);
		$player->getInventory()->setItemInHand($replacement);

		$returned = [];
		self::assertSame($expected, $replacement->onClickAir($player, Vector3::zero(), $returned));
		self::assertSame([], $returned);
		$swapped = $expected === ItemUseResult::SUCCESS;
		self::assertTrue($player->getArmorInventory()->getHelmet()->equalsExact($swapped ? $replacement : $helmet));
		self::assertTrue($player->getInventory()->getItemInHand()->equalsExact($swapped ? $helmet : $replacement));
	}

	public function testCursedArmorStillWearsAndBreaks() : void{
		$player = BindingTestPlayer::create(GameMode::SURVIVAL);
		$armor = $player->getArmorInventory();
		$helmet = self::cursedHelmet();
		$helmet->setDamage($helmet->getMaxDurability() - 2);
		$armor->setHelmet($helmet);

		$player->damageArmor(4.0);
		$worn = $armor->getHelmet();
		self::assertInstanceOf(Armor::class, $worn);
		self::assertSame($helmet->getMaxDurability() - 1, $worn->getDamage());
		self::assertTrue($worn->hasEnchantment(VanillaEnchantments::BINDING()));

		$player->damageArmor(4.0);
		self::assertTrue($armor->getHelmet()->isNull());
	}

	public function testPluginCanClearCursedArmorDirectly() : void{
		$player = BindingTestPlayer::create(GameMode::SURVIVAL);
		$armor = $player->getArmorInventory();
		$helmet = self::cursedHelmet();
		$armor->setHelmet($helmet);
		self::assertTrue($armor->getHelmet()->equalsExact($helmet));

		$armor->clear(ArmorInventory::SLOT_HEAD);
		self::assertTrue($armor->getHelmet()->isNull());
	}
}

final class BindingTestPlayer extends Player{

	public static function create(GameMode $gamemode) : self{
		$player = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$player->gamemode = $gamemode;
		$player->inventory = new PlayerInventory($player);
		$player->armorInventory = new ArmorInventory($player);
		return $player;
	}

	public function broadcastSound(Sound $sound, ?array $targets = null) : void{}

	public function __destruct(){}
}
