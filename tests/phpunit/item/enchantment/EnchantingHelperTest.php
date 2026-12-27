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

namespace pocketmine\item\enchantment;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\item\VanillaItems as Items;
use pocketmine\math\Vector3;
use pocketmine\utils\Random;
use pocketmine\world\Position;
use pocketmine\world\World;
use function abs;
use function count;
use function max;

final class EnchantingHelperTest extends TestCase{

	private function table(bool $blocked = false) : Position{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlock")->willReturnCallback(static function(Vector3 $pos) use ($blocked) : Block{
			if(max(abs($pos->getFloorX()), abs($pos->getFloorZ())) === 2){
				return VanillaBlocks::BOOKSHELF();
			}
			return $blocked ? VanillaBlocks::STONE() : VanillaBlocks::AIR();
		});
		return new Position(0, 64, 0, $world);
	}

	public function testBookshelfCapAndObstruction() : void{
		$table = $this->table();
		$blocked = $this->table(true);
		$item = Items::DIAMOND_PICKAXE();
		foreach([5, 37, 91, 1314, 42091] as $seed){
			$options = EnchantingHelper::generateOptions($table, $item, $seed);
			self::assertCount(3, $options);
			self::assertSame(30, $options[2]->getRequiredXpLevel());
			self::assertLessThanOrEqual(10, $options[0]->getRequiredXpLevel());
			self::assertLessThanOrEqual(21, $options[1]->getRequiredXpLevel());
			self::assertLessThanOrEqual(8, EnchantingHelper::generateOptions($blocked, $item, $seed)[2]->getRequiredXpLevel());
		}
	}

	public function testPrimaryEnchantmentsAndDisabledRows() : void{
		$table = $this->table();
		$registry = AvailableEnchantmentRegistry::getInstance();
		foreach([Items::DIAMOND_HELMET(), Items::DIAMOND_CHESTPLATE(), Items::DIAMOND_LEGGINGS(), Items::DIAMOND_BOOTS()] as $armor){
			$types = $registry->getPrimaryEnchantmentsForItem($armor);
			self::assertContains(VanillaEnchantments::THORNS(), $types);
			self::assertNotContains(VanillaEnchantments::MENDING(), $types);
		}
		$shears = Items::SHEARS();
		self::assertTrue($registry->isAvailableForItem(VanillaEnchantments::EFFICIENCY(), $shears));
		self::assertSame([], EnchantingHelper::generateOptions($table, $shears, 12));
		$enchanted = Items::DIAMOND_SWORD()->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS()));
		self::assertSame([], EnchantingHelper::generateOptions($table, $enchanted, 12));

		$options = EnchantingHelper::generateOptions($this->table(true), Items::FISHING_ROD(), 12);
		self::assertCount(3, $options);
		self::assertSame([], $options[0]->getEnchantments());
		self::assertSame(0, $options[0]->getRequiredXpLevel());
	}

	public function testTridentEnchantments() : void{
		$registry = AvailableEnchantmentRegistry::getInstance();
		$item = Items::TRIDENT();
		$primary = $registry->getPrimaryEnchantmentsForItem($item);
		self::assertContains(VanillaEnchantments::UNBREAKING(), $primary);
		foreach([VanillaEnchantments::MENDING(), VanillaEnchantments::VANISHING()] as $enchantment){
			self::assertNotContains($enchantment, $primary);
			self::assertTrue($registry->isAvailableForItem($enchantment, $item));
		}
		self::assertFalse($registry->isAvailableForItem(VanillaEnchantments::SHARPNESS(), $item));
	}

	public function testCompassesOnlyAcceptVanishingAsSecondary() : void{
		$registry = AvailableEnchantmentRegistry::getInstance();
		foreach([Items::COMPASS(), Items::RECOVERY_COMPASS(), Items::LODESTONE_COMPASS()] as $compass){
			self::assertSame([], $registry->getPrimaryEnchantmentsForItem($compass));
			self::assertTrue($registry->isAvailableForItem(VanillaEnchantments::VANISHING(), $compass));
			self::assertFalse($registry->isAvailableForItem(VanillaEnchantments::MENDING(), $compass));
		}
	}

	public function testSpearAndMaceEnchantments() : void{
		$registry = AvailableEnchantmentRegistry::getInstance();
		$spear = Items::DIAMOND_SPEAR();
		$mace = Items::MACE();
		foreach([$spear, $mace] as $weapon){
			$primary = $registry->getPrimaryEnchantmentsForItem($weapon);
			self::assertContains(VanillaEnchantments::FIRE_ASPECT(), $primary);
			self::assertContains(VanillaEnchantments::UNBREAKING(), $primary);
			self::assertNotContains(VanillaEnchantments::MENDING(), $primary);
			self::assertTrue($registry->isAvailableForItem(VanillaEnchantments::MENDING(), $weapon));
		}
		foreach([VanillaEnchantments::SHARPNESS(), VanillaEnchantments::KNOCKBACK()] as $enchantment){
			self::assertContains($enchantment, $registry->getPrimaryEnchantmentsForItem($spear));
			self::assertFalse($registry->isAvailableForItem($enchantment, $mace));
		}
	}

	public function testHighPowerProtectionOptions() : void{
		foreach([VanillaEnchantments::FEATHER_FALLING(), VanillaEnchantments::PROJECTILE_PROTECTION(), VanillaEnchantments::BLAST_PROTECTION(), VanillaEnchantments::FIRE_PROTECTION()] as $type){
			self::assertGreaterThanOrEqual(48, $type->getMaxEnchantingPower(4));
		}
	}

	public function testExtraRollsAndConflictsWithFixedSeeds() : void{
		$seeds = new Random(92731);
		$table = $this->table();
		$single = $triple = 0;
		for($i = 0; $i < 256; ++$i){
			$seed = $seeds->nextInt();
			$chest = EnchantingHelper::generateOptions($table, Items::DIAMOND_CHESTPLATE(), $seed)[2];
			$pick = EnchantingHelper::generateOptions($table, Items::DIAMOND_PICKAXE(), $seed)[2];
			if(count($chest->getEnchantments()) === 1){
				++$single;
			}
			if(count($pick->getEnchantments()) === 3){
				++$triple;
			}
			foreach([$chest, $pick] as $option){
				$types = [];
				foreach($option->getEnchantments() as $instance){
					$type = $instance->getType();
					foreach($types as $other){
						self::assertNotSame($type, $other);
						self::assertTrue($type->isCompatibleWith($other));
					}
					$types[] = $type;
				}
			}
		}
		// Bedrock 1.26.70.3 at level 30, 24,576 rolls each: 56.4% single and 36.6% triple.
		self::assertEqualsWithDelta(0.564, $single / 256, 0.09);
		self::assertEqualsWithDelta(0.366, $triple / 256, 0.09);
	}
}
