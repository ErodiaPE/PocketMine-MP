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

namespace pocketmine\inventory\transaction;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\AttributeMap;
use pocketmine\entity\ExperienceManager;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\item\enchantment\EnchantingHelper;
use pocketmine\item\enchantment\EnchantingOption;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\VanillaItems;
use pocketmine\player\GameMode;
use pocketmine\player\Player;

final class EnchantingTransactionTest extends TestCase{

	private static function option(int $level) : EnchantingOption{
		return new EnchantingOption($level, "test", [
			new EnchantmentInstance(VanillaEnchantments::EFFICIENCY(), 1)
		]);
	}

	private static function createTransaction(Player $source, int $requiredLevel, int $cost, int $lapisSpent, SimpleInventory $inventory) : EnchantingTransaction{
		$option = self::option($requiredLevel);
		$transaction = new EnchantingTransaction($source, $option, $cost);
		$input = VanillaItems::DIAMOND_PICKAXE();
		$lapis = VanillaItems::LAPIS_LAZULI()->setCount(5);
		$inventory->setItem(0, $input);
		$inventory->setItem(1, $lapis);
		$transaction->addAction(new SlotChangeAction($inventory, 0, $input, EnchantingHelper::enchantItem($input, $option->getEnchantments())));
		$transaction->addAction(new SlotChangeAction($inventory, 1, $lapis, (clone $lapis)->setCount(5 - $lapisSpent)));
		return $transaction;
	}

	/**
	 * @return array<string, array{int, int}>
	 */
	public static function costProvider() : array{
		return [
			"first option" => [1, 1],
			"second option" => [2, 2],
			"level 30 option" => [30, 3],
		];
	}

	/**
	 * @dataProvider costProvider
	 */
	public function testSuccessfulEnchantConsumesOnlyTheOptionCost(int $requiredLevel, int $cost) : void{
		$player = EnchantingTransactionTestPlayer::create($requiredLevel);
		$inventory = new SimpleInventory(2);
		$transaction = self::createTransaction($player, $requiredLevel, $cost, $cost, $inventory);

		$transaction->execute();

		self::assertTrue($transaction->hasExecuted());
		self::assertSame($requiredLevel - $cost, $player->getXpManager()->getXpLevel());
		self::assertSame(0.5, $player->getXpManager()->getXpProgress());
		self::assertSame(5 - $cost, $inventory->getItem(1)->getCount());
		self::assertTrue($inventory->getItem(0)->hasEnchantment(VanillaEnchantments::EFFICIENCY(), 1));
	}

	public function testRejectsLevelBelowTheOptionRequirement() : void{
		$player = EnchantingTransactionTestPlayer::create(29);
		$transaction = self::createTransaction($player, 30, 3, 3, new SimpleInventory(2));

		$this->expectException(TransactionValidationException::class);
		$this->expectExceptionMessage("less than the required XP level 30");
		$transaction->execute();
	}

	public function testRejectsInsufficientLapis() : void{
		$player = EnchantingTransactionTestPlayer::create(30);
		$transaction = self::createTransaction($player, 30, 3, 2, new SimpleInventory(2));

		$this->expectException(TransactionValidationException::class);
		$this->expectExceptionMessage("lapis lazuli spent to be 3, but received 2");
		$transaction->execute();
	}

	public function testRejectsAnEmptyTransaction() : void{
		$transaction = new EnchantingTransaction(EnchantingTransactionTestPlayer::create(30), self::option(30), 3);

		$this->expectException(TransactionValidationException::class);
		$this->expectExceptionMessage("must have at least one action");
		$transaction->execute();
	}

	public function testRejectsDisabledOptionBeforeSpendingResources() : void{
		$player = EnchantingTransactionTestPlayer::create(30);
		$transaction = new EnchantingTransaction($player, new EnchantingOption(0, "", []), 3);
		$this->expectException(TransactionValidationException::class);
		$this->expectExceptionMessage("empty enchanting option");
		$transaction->execute();
	}
}

final class EnchantingTransactionTestPlayer extends Player{

	public static function create(int $level) : self{
		$player = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$player->gamemode = GameMode::SURVIVAL;
		$player->attributeMap = new AttributeMap();
		$player->xpManager = new ExperienceManager($player);
		$player->xpManager->setXpAndProgressNoEvent($level, 0.5);
		return $player;
	}

	public function __destruct(){}
}
