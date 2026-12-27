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

namespace pocketmine\block;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\DripstoneThickness;
use pocketmine\block\utils\DyeColor;
use pocketmine\event\block\BlockFormEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\item\Potion;
use pocketmine\item\PotionType;
use pocketmine\item\SplashPotion;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\plugin\Plugin;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\World;

final class CauldronTest extends TestCase{

	/**
	 * @param array<int, Block> $column Blocks indexed by their Y coordinate at X = Z = 0
	 */
	private function createWorld(array &$column) : World{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlockAt")->willReturnCallback(static function(int $x, int $y, int $z) use (&$column, $world) : Block{
			$block = clone ($column[$y] ?? VanillaBlocks::AIR());
			$block->position($world, $x, $y, $z);
			return $block;
		});
		$world->method("setBlock")->willReturnCallback(static function(Vector3 $position, Block $block) use (&$column) : void{
			$column[$position->getFloorY()] = clone $block;
		});
		return $world;
	}

	/** @return iterable<string, array{int, int, int, int}> */
	public static function arrowQuantities() : iterable{
		$expectedByLevel = [
			// Pairs of converted arrows and remaining levels for stacks of 1, 16, 17, 32, 33 and 64.
			1 => [[1, 0], [16, 0], [16, 0], [16, 0], [16, 0], [16, 0]],
			2 => [[1, 0], [16, 0], [16, 0], [16, 0], [16, 0], [16, 0]],
			3 => [[1, 0], [16, 0], [16, 0], [16, 0], [16, 0], [16, 0]],
			4 => [[1, 3], [16, 3], [17, 0], [32, 0], [32, 0], [32, 0]],
			5 => [[1, 4], [16, 4], [17, 1], [32, 1], [32, 1], [32, 1]],
			6 => [[1, 5], [16, 5], [17, 2], [32, 2], [33, 0], [64, 0]]
		];
		$stackSizes = [1, 16, 17, 32, 33, 64];
		foreach($expectedByLevel as $level => $expected){
			foreach($expected as $index => [$converted, $remaining]){
				$count = $stackSizes[$index];
				yield "$level levels and $count arrows" => [$level, $count, $converted, $remaining];
			}
		}
	}

	#[DataProvider("arrowQuantities")]
	public function testTippingConsumesOnlyConvertedArrows(int $fillLevel, int $count, int $converted, int $leftoverLevels) : void{
		$column = [
			0 => VanillaBlocks::POTION_CAULDRON()->setFillLevel($fillLevel)->setPotionItem(VanillaItems::SPLASH_POTION()->setType(PotionType::POISON))
		];
		$world = $this->createWorld($column);
		$arrows = VanillaItems::ARROW()->setCount($count)->setCustomName("Marked arrows");
		$returned = [];
		$world->getBlockAt(0, 0, 0)->onInteract($arrows, Facing::UP, Vector3::zero(), returnedItems: $returned);
		self::assertSame($count - $converted, $arrows->getCount());
		self::assertCount(1, $returned);
		self::assertTrue($returned[0]->equalsExact(VanillaItems::ARROW()->setPotionType(PotionType::POISON)->setCount($converted)->setCustomName("Marked arrows")));

		if($leftoverLevels === 0){
			self::assertInstanceOf(Cauldron::class, $column[0]);
		}else{
			self::assertInstanceOf(PotionCauldron::class, $column[0]);
			self::assertSame($leftoverLevels, $column[0]->getFillLevel());
		}
	}

	public function testCustomPotionCannotBeMultipliedWithPlainPotions() : void{
		$plain = VanillaItems::POTION()->setType(PotionType::HEALING);
		$custom = (clone $plain)->setCustomName("Elixir");
		foreach([[$custom, $plain], [$plain, $custom]] as [$first, $second]){
			$column = [0 => VanillaBlocks::CAULDRON()];
			$world = $this->createWorld($column);
			$returned = [];
			$world->getBlockAt(0, 0, 0)->onInteract(clone $first, Facing::UP, Vector3::zero(), returnedItems: $returned);
			$rejected = clone $second;
			$returned = [];
			$world->getBlockAt(0, 0, 0)->onInteract($rejected, Facing::UP, Vector3::zero(), returnedItems: $returned);
			self::assertSame([], $returned);
			self::assertTrue($rejected->equalsExact($second));

			$world->getBlockAt(0, 0, 0)->onInteract(clone $first, Facing::UP, Vector3::zero(), returnedItems: $returned);
			$returned = [];
			for($i = 0; $i < 3; ++$i){
				$world->getBlockAt(0, 0, 0)->onInteract(VanillaItems::GLASS_BOTTLE(), Facing::UP, Vector3::zero(), returnedItems: $returned);
			}
			self::assertCount(2, $returned);
			self::assertTrue($returned[0]->equalsExact($first));
			self::assertTrue($returned[1]->equalsExact($first));
		}
	}

	public function testNonConvertibleItemsAreLeftAlone() : void{
		$cauldron = VanillaBlocks::POTION_CAULDRON()->setPotionItem(VanillaItems::POTION()->setType(PotionType::POISON));
		foreach([
			[$cauldron, VanillaItems::ARROW()->setPotionType(PotionType::SLOWNESS)->setCount(16)],
			[$cauldron, VanillaItems::ARROW()->setCount(0)],
			[$cauldron, VanillaItems::APPLE()],
			[VanillaBlocks::POTION_CAULDRON(), VanillaItems::ARROW()],
			[VanillaBlocks::WATER_CAULDRON()->setFillLevel(6), VanillaItems::ARROW()]
		] as [$block, $item]){
			$column = [0 => $block];
			$original = clone $item;
			$returned = [];
			$this->createWorld($column)->getBlockAt(0, 0, 0)->onInteract($item, Facing::UP, Vector3::zero(), returnedItems: $returned);
			self::assertTrue($item->equalsExact($original));
			self::assertSame([], $returned);
			self::assertSame($block, $column[0]);
		}
	}

	/** @return iterable<string, array{Potion|SplashPotion, PotionType}> */
	public static function potionVariants() : iterable{
		yield "drinkable potion" => [VanillaItems::POTION(), PotionType::AWKWARD];
		yield "splash potion" => [VanillaItems::SPLASH_POTION(), PotionType::LONG_POISON];
		yield "lingering potion" => [VanillaItems::LINGERING_POTION(), PotionType::STRONG_HARMING];
		yield "wind charging potion" => [VanillaItems::POTION(), PotionType::WIND_CHARGED];
		yield "extended freezing potion" => [VanillaItems::LINGERING_POTION(), PotionType::LONG_FREEZING];
	}

	#[DataProvider("potionVariants")]
	public function testPotionVariantsCanFillACauldronAndTipArrows(Potion|SplashPotion $potion, PotionType $type) : void{
		$column = [0 => VanillaBlocks::CAULDRON()];
		$world = $this->createWorld($column);
		$returned = [];
		$world->getBlockAt(0, 0, 0)->onInteract($potion->setType($type), Facing::UP, Vector3::zero(), returnedItems: $returned);
		self::assertTrue($potion->isNull());
		self::assertCount(1, $returned);
		self::assertTrue($returned[0]->equalsExact(VanillaItems::GLASS_BOTTLE()));
		self::assertInstanceOf(PotionCauldron::class, $column[0]);
		self::assertSame(2, $column[0]->getFillLevel());

		$arrows = VanillaItems::ARROW()->setCount(16);
		$returned = [];
		$world->getBlockAt(0, 0, 0)->onInteract($arrows, Facing::UP, Vector3::zero(), returnedItems: $returned);
		self::assertTrue($arrows->isNull());
		self::assertCount(1, $returned);
		self::assertTrue($returned[0]->equalsExact(VanillaItems::ARROW()->setPotionType($type)->setCount(16)));
		self::assertInstanceOf(Cauldron::class, $world->getBlockAt(0, 0, 0));
	}

	/**
	 * @param array<int, Block> $column
	 */
	private function tickUntilCauldronChanges(array &$column, int $y) : void{
		$original = $column[$y];
		$world = $this->createWorld($column);
		$root = $world->getBlockAt(0, 16, 0);
		for($tick = 0; $tick < 512 && $column[$y] === $original; ++$tick){
			$root->onRandomTick();
		}
	}

	/** @return iterable<string, array{Liquid, Block, int, int}> */
	public static function dripFills() : iterable{
		yield "water starts filling" => [VanillaBlocks::WATER(), VanillaBlocks::CAULDRON(), BlockTypeIds::WATER_CAULDRON, 1];
		yield "water eventually fills" => [VanillaBlocks::WATER(), VanillaBlocks::WATER_CAULDRON()->setFillLevel(5), BlockTypeIds::WATER_CAULDRON, 6];
		yield "lava fills in one drip" => [VanillaBlocks::LAVA(), VanillaBlocks::CAULDRON(), BlockTypeIds::LAVA_CAULDRON, 6];
	}

	#[DataProvider("dripFills")]
	public function testLiquidDripsThroughAStalactite(Liquid $source, Block $cauldron, int $typeId, int $fillLevel) : void{
		$column = [
			18 => $source,
			17 => VanillaBlocks::STONE(),
			16 => VanillaBlocks::POINTED_DRIPSTONE()->setHanging(true)->setThickness(DripstoneThickness::FRUSTUM),
			15 => VanillaBlocks::POINTED_DRIPSTONE()->setHanging(true),
			5 => $cauldron
		];
		$this->tickUntilCauldronChanges($column, 5);
		self::assertInstanceOf(FillableCauldron::class, $column[5]);
		self::assertSame($typeId, $column[5]->getTypeId());
		self::assertSame($fillLevel, $column[5]->getFillLevel());
		self::assertSame($source, $column[18]);
	}

	public function testDripsCannotFillObstructedOrIncompatibleCauldrons() : void{
		foreach([
			[VanillaBlocks::WATER(), VanillaBlocks::CAULDRON(), VanillaBlocks::TORCH(), 14],
			[VanillaBlocks::WATER(), VanillaBlocks::CAULDRON(), VanillaBlocks::AIR(), 5],
			[VanillaBlocks::WATER()->setDecay(1), VanillaBlocks::CAULDRON(), VanillaBlocks::AIR(), 14],
			[VanillaBlocks::WATER(), VanillaBlocks::WATER_CAULDRON()->setCustomWaterColor(DyeColor::BLUE->getRgbValue()), VanillaBlocks::AIR(), 14],
			[VanillaBlocks::WATER(), VanillaBlocks::POTION_CAULDRON(), VanillaBlocks::AIR(), 14],
			[VanillaBlocks::LAVA(), VanillaBlocks::WATER_CAULDRON(), VanillaBlocks::AIR(), 14]
		] as [$source, $cauldron, $obstruction, $y]){
			$column = [
				18 => $source,
				17 => VanillaBlocks::STONE(),
				16 => VanillaBlocks::POINTED_DRIPSTONE()->setHanging(true),
				15 => $obstruction,
				$y => $cauldron
			];
			$this->tickUntilCauldronChanges($column, $y);
			self::assertSame($cauldron, $column[$y]);
		}
	}

	public function testPluginCanCancelFillingByDripstone() : void{
		$cauldron = VanillaBlocks::CAULDRON();
		$column = [
			18 => VanillaBlocks::LAVA(),
			17 => VanillaBlocks::STONE(),
			16 => VanillaBlocks::POINTED_DRIPSTONE()->setHanging(true),
			15 => $cauldron
		];
		$called = false;
		$listener = new RegisteredListener(
			static function(BlockFormEvent $event) use (&$called) : void{
				$called = true;
				$event->cancel();
			},
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(BlockFormEvent::class);
		$handlers->register($listener);
		try{
			$this->tickUntilCauldronChanges($column, 15);
		}finally{
			$handlers->unregister($listener);
		}
		self::assertTrue($called);
		self::assertSame($cauldron, $column[15]);
	}
}
