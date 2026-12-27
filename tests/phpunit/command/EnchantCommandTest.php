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

namespace pocketmine\command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\command\defaults\EnchantCommand;
use pocketmine\data\bedrock\EnchantmentIdMap;
use pocketmine\entity\Entity;
use pocketmine\inventory\PlayerInventory;
use pocketmine\item\EnchantedBook;
use pocketmine\item\enchantment\AvailableEnchantmentRegistry;
use pocketmine\item\enchantment\Enchantment;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\Rarity;
use pocketmine\item\enchantment\StringToEnchantmentParser;
use pocketmine\item\enchantment\VanillaEnchantments as Enchantments;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\lang\KnownTranslationFactory;
use pocketmine\lang\Translatable;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\permission\Permission;
use pocketmine\permission\PermissionManager;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\utils\TextFormat;
use pocketmine\world\World;

final class EnchantCommandTest extends TestCase{
	/** @var list<Permission> */
	private array $registeredPermissions = [];

	protected function setUp() : void{
		$manager = PermissionManager::getInstance();
		foreach([DefaultPermissionNames::COMMAND_ENCHANT_SELF, DefaultPermissionNames::COMMAND_ENCHANT_OTHER] as $name){
			$permission = new Permission($name);
			if($manager->addPermission($permission)){
				$this->registeredPermissions[] = $permission;
			}
		}
	}

	protected function tearDown() : void{
		$manager = PermissionManager::getInstance();
		foreach($this->registeredPermissions as $permission){
			$manager->removePermission($permission);
		}
	}

	private function playerHolding(Item $item, Translatable $message, int $messageCount = 1) : Player{
		$sender = self::createMock(Player::class);
		$sender->method("getName")->willReturn("EnchantTester");
		$sender->method("getServer")->willReturn(self::createStub(Server::class));
		$world = self::createStub(World::class);
		$world->method("isGameRuleEnabled")->willReturn(true);
		$sender->method("getWorld")->willReturn($world);
		$sender->method("hasPermission")->willReturnCallback(static fn(string $permission) : bool => $permission === DefaultPermissionNames::COMMAND_ENCHANT_SELF);
		$sender->expects(self::exactly($messageCount))->method("sendMessage")->with(self::equalTo($message));

		$inventory = new PlayerInventory($sender);
		$inventory->setItemInHand($item);
		$sender->method("getInventory")->willReturn($inventory);
		// The simulated sender has no live world or session to dispose.
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($sender, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($sender, new \PrefixedLogger(self::createStub(\Logger::class), "enchant test"));
		return $sender;
	}

	/** @return iterable<string, array{Item, list<string>, Enchantment, int}> */
	public static function vanillaArguments() : iterable{
		yield "plain name" => [VanillaItems::DIAMOND_SWORD(), ["smite", "5"], Enchantments::SMITE(), 5];
		yield "numeric ID with default rank" => [VanillaItems::DIAMOND_SWORD(), ["14"], Enchantments::LOOTING(), 1];
		yield "namespaced name" => [VanillaItems::CROSSBOW(), ["minecraft:quick_charge", "3"], Enchantments::QUICK_CHARGE(), 3];
	}

	/** @param list<string> $arguments */
	#[DataProvider("vanillaArguments")]
	public function testVanillaNameAndNumericId(Item $item, array $arguments, Enchantment $type, int $level) : void{
		$player = $this->playerHolding($item, KnownTranslationFactory::commands_enchant_success("EnchantTester"));
		self::assertTrue((new EnchantCommand())->execute($player, "enchant", ["@s", ...$arguments]));
		$result = $player->getInventory()->getItemInHand();
		self::assertSame($item->getTypeId(), $result->getTypeId());
		self::assertSame($level, $result->getEnchantmentLevel($type));
	}

	public function testIncompatibleEnchantmentsAreRejectedWithoutChangingTheItem() : void{
		foreach([
			[Enchantments::SHARPNESS(), "smite"],
			[Enchantments::SMITE(), "sharpness"],
		] as [$existing, $requested]){
			$original = VanillaItems::DIAMOND_SWORD()->addEnchantment(new EnchantmentInstance($existing, 4));
			$player = $this->playerHolding($original, KnownTranslationFactory::commands_enchant_cantEnchant());
			self::assertTrue((new EnchantCommand())->execute($player, "enchant", ["@s", $requested, "1"]));
			self::assertTrue($original->equalsExact($player->getInventory()->getItemInHand()));
		}
	}

	public function testEnchantmentCannotBeAppliedToAnUnsupportedItem() : void{
		$original = VanillaItems::FISHING_ROD();
		$player = $this->playerHolding($original, KnownTranslationFactory::commands_enchant_cantEnchant());
		self::assertTrue((new EnchantCommand())->execute($player, "enchant", ["@s", "wind_burst"]));
		self::assertTrue($original->equalsExact($player->getInventory()->getItemInHand()));
	}

	public function testLevelAboveMaximumLeavesTheItemUntouched() : void{
		$original = VanillaItems::DIAMOND_SWORD()->addEnchantment(new EnchantmentInstance(Enchantments::LOOTING(), 2));
		$player = $this->playerHolding($original, KnownTranslationFactory::commands_generic_num_tooBig("4", "3")->prefix(TextFormat::RED));
		self::assertFalse((new EnchantCommand())->execute($player, "enchant", ["@s", "looting", "4"]));
		self::assertTrue($original->equalsExact($player->getInventory()->getItemInHand()));
	}

	public function testBookBecomesAnEnchantedBookAndCanKeepReceivingEnchantments() : void{
		$player = $this->playerHolding(VanillaItems::BOOK(), KnownTranslationFactory::commands_enchant_success("EnchantTester"), 2);
		$command = new EnchantCommand();
		self::assertTrue($command->execute($player, "enchant", ["@s", "wind_burst", "3"]));
		$result = $player->getInventory()->getItemInHand();
		self::assertInstanceOf(EnchantedBook::class, $result);
		self::assertSame(3, $result->getEnchantmentLevel(Enchantments::WIND_BURST()));

		self::assertTrue($command->execute($player, "enchant", ["@s", "mending"]));
		$result = $player->getInventory()->getItemInHand();
		self::assertInstanceOf(EnchantedBook::class, $result);
		self::assertSame(3, $result->getEnchantmentLevel(Enchantments::WIND_BURST()));
		self::assertSame(1, $result->getEnchantmentLevel(Enchantments::MENDING()));
	}

	public function testCustomEnchantmentsStillApplyWithoutAVanillaItemTagRegistration() : void{
		$originalMap = EnchantmentIdMap::getInstance();
		$originalParser = StringToEnchantmentParser::getInstance();
		EnchantmentIdMap::setInstance(clone $originalMap);
		StringToEnchantmentParser::setInstance(clone $originalParser);

		try{
			$custom = new Enchantment("Test enchantment", Rarity::COMMON, 0, 0, 2);
			EnchantmentIdMap::getInstance()->register(200, $custom);
			StringToEnchantmentParser::getInstance()->register("test_enchantment", static fn() : Enchantment => $custom);
			self::assertFalse(AvailableEnchantmentRegistry::getInstance()->isRegistered($custom));

			$player = $this->playerHolding(VanillaItems::STICK(), KnownTranslationFactory::commands_enchant_success("EnchantTester"), 2);
			$command = new EnchantCommand();
			self::assertTrue($command->execute($player, "enchant", ["@s", "test_enchantment"]));
			self::assertSame(1, $player->getInventory()->getItemInHand()->getEnchantmentLevel($custom));
			self::assertTrue($command->execute($player, "enchant", ["@s", "200", "2"]));
			self::assertSame(2, $player->getInventory()->getItemInHand()->getEnchantmentLevel($custom));
		}finally{
			EnchantmentIdMap::setInstance($originalMap);
			StringToEnchantmentParser::setInstance($originalParser);
		}
	}
}
