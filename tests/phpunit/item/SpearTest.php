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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\AttributeMap;
use pocketmine\entity\HungerManager;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use function max;

final class SpearTest extends TestCase{

	/** @return \Generator<string, array{Spear, int, int}, void, void> */
	public static function spearTiers() : \Generator{
		yield "wood" => [VanillaItems::WOODEN_SPEAR(), 2, 13];
		yield "stone" => [VanillaItems::STONE_SPEAR(), 3, 15];
		yield "copper" => [VanillaItems::COPPER_SPEAR(), 3, 17];
		yield "iron" => [VanillaItems::IRON_SPEAR(), 4, 19];
		yield "gold" => [VanillaItems::GOLDEN_SPEAR(), 2, 19];
		yield "diamond" => [VanillaItems::DIAMOND_SPEAR(), 5, 21];
		yield "netherite" => [VanillaItems::NETHERITE_SPEAR(), 6, 23];
	}

	#[DataProvider("spearTiers")]
	public function testJabDamageAndCooldown(Spear $spear, int $damage, int $cooldown) : void{
		self::assertSame($damage, $spear->getAttackPoints());
		self::assertSame($cooldown, $spear->getCooldownTicks());
		self::assertSame("spear", $spear->getCooldownTag());

		$player = $this->makePlayer($spear);
		$player->expects(self::never())->method("setMotion");
		$spear->onJab($player);
		self::assertSame(0, $spear->getDamage());
	}

	/** @return iterable<string, array{Spear, int}> */
	public static function lungeTiers() : iterable{
		foreach(self::spearTiers() as $name => [$spear]){
			yield $name => [$spear, 2];
		}
		yield "level I" => [VanillaItems::IRON_SPEAR(), 1];
		yield "level III" => [VanillaItems::IRON_SPEAR(), 3];
	}

	#[DataProvider("lungeTiers")]
	public function testLungeAppliesHorizontalMotionAndConsumesResources(Spear $spear, int $level) : void{
		$spear->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LUNGE(), $level));
		$player = $this->makePlayer($spear);
		$player->expects(self::once())->method("setMotion")->willReturnCallback(static function(Vector3 $motion) use ($level) : bool{
			self::assertEqualsWithDelta(0.1 + (0.6 * 0.458 * $level), $motion->x, 1e-8);
			self::assertSame(0.2, $motion->y);
			self::assertSame(-0.1, $motion->z);
			return true;
		});

		$spear->onJab($player);
		$hunger = $player->getHungerManager();
		self::assertSame(1, $spear->getDamage());
		self::assertSame(0.0, $hunger->getSaturation());
		self::assertSame(14.0 - max(0, $level - 1), $hunger->getFood());
	}

	public function testCancelledMotionKeepsDurabilityAndHunger() : void{
		$spear = VanillaItems::IRON_SPEAR();
		$spear->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LUNGE(), 3));
		$player = $this->makePlayer($spear);
		$player->expects(self::once())->method("setMotion")->willReturn(false);
		$spear->onJab($player);
		self::assertUnchangedResources($player, $spear, 14.0);
	}

	/** @return iterable<string, array{float, bool, bool}> */
	public static function blockedLunges() : iterable{
		yield "touching water" => [14.0, true, false];
		yield "not enough hunger" => [5.0, false, false];
		yield "gliding" => [14.0, false, true];
	}

	#[DataProvider("blockedLunges")]
	public function testRestrictedLungeKeepsDurabilityAndHunger(float $food, bool $inWater, bool $gliding) : void{
		$spear = VanillaItems::IRON_SPEAR();
		$spear->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LUNGE(), 3));
		$player = $this->makePlayer($spear, $food, $inWater, $gliding);
		$player->expects(self::never())->method("setMotion");
		$spear->onJab($player);
		self::assertUnchangedResources($player, $spear, $food);
	}

	public function testCreativeLungeDoesNotRequireOrConsumeFoodOrDurability() : void{
		$spear = VanillaItems::IRON_SPEAR();
		$spear->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LUNGE(), 3));
		$player = $this->makePlayer($spear, food: 0.0, finiteResources: false);
		$player->expects(self::once())->method("setMotion")->willReturn(true);
		$spear->onJab($player);
		self::assertUnchangedResources($player, $spear, 0.0);
	}

	private static function assertUnchangedResources(Player $player, Spear $spear, float $food) : void{
		self::assertSame(0, $spear->getDamage());
		$hunger = $player->getHungerManager();
		self::assertSame($food, $hunger->getFood());
		self::assertSame(1.0, $hunger->getSaturation());
		self::assertSame(0.0, $hunger->getExhaustion());
	}

	private function makePlayer(Spear $spear, float $food = 14.0, bool $inWater = false, bool $gliding = false, bool $finiteResources = true) : SpearTestPlayer&MockObject{
		$player = self::createMock(SpearTestPlayer::class);
		$player->method("getAttributeMap")->willReturn(new AttributeMap());
		$hunger = new HungerManager($player);
		$hunger->setFood($food);
		$hunger->setSaturation(1.0);
		$hunger->setExhaustion(0.0);
		$player->method("getHungerManager")->willReturn($hunger);
		$player->method("isInWater")->willReturn($inWater);
		$player->method("isGliding")->willReturn($gliding);
		$player->method("hasFiniteResources")->willReturn($finiteResources);
		$player->method("getDirectionVector")->willReturn(new Vector3(0.6, 0.8, 0));
		$player->method("getMotion")->willReturn(new Vector3(0.1, 0.2, -0.1));
		$player->expects(self::once())->method("resetItemCooldown")->with(self::identicalTo($spear));

		return $player;
	}
}

class SpearTestPlayer extends Player{

	public function __destruct(){}
}
