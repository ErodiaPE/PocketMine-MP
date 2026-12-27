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
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\object\ItemEntity;
use pocketmine\entity\projectile\FishingHook;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\player\PlayerFishEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\enchantment\AvailableEnchantmentRegistry;
use pocketmine\item\enchantment\VanillaEnchantments as Enchantments;
use pocketmine\item\fishing\FishingLoot;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\TimingsHandler;
use pocketmine\utils\Random;
use pocketmine\world\World;
use Ramsey\Uuid\Uuid;

final class FishingRodTest extends TestCase{

	private function player(World $world) : Player{
		$server = self::createStub(Server::class);
		$server->method("getExperiments")->willReturn(new BedrockExperiments(["offhand_parity" => true], self::createStub(\Logger::class)));
		$player = new class($server, $world) extends Player{
			/** @phpstan-ignore constructor.missingParentCall (sessionless player) */
			public function __construct(Server $server, World $world){
				$this->id = self::nextRuntimeId();
				$this->uuid = Uuid::uuid4();
				$this->server = $server;
				$this->location = new Location(0, 64, 0, $world, 0, 0);
				$this->size = $this->getInitialSizeInfo();
				$this->gamemode = GameMode::SURVIVAL;
				$this->inventory = new PlayerInventory($this);
				$this->offHandInventory = new PlayerOffHandInventory($this);
			}

			public function isConnected() : bool{ return true; }

			public function __destruct(){}
		};
		$player->getInventory()->setItemInHand(VanillaItems::FISHING_ROD());
		return $player;
	}

	public function testFishingEnchantmentsAreAvailableAtTable() : void{
		$registry = AvailableEnchantmentRegistry::getInstance();
		$rodEnchantments = $registry->getPrimaryEnchantmentsForItem(VanillaItems::FISHING_ROD());
		self::assertContains(Enchantments::LURE(), $rodEnchantments);
		self::assertContains(Enchantments::LUCK_OF_THE_SEA(), $rodEnchantments);
		$bookEnchantments = $registry->getPrimaryEnchantmentsForItem(VanillaItems::BOOK());
		self::assertNotContains(Enchantments::MENDING(), $bookEnchantments);
		self::assertNotContains(Enchantments::SWIFT_SNEAK(), $bookEnchantments);
		self::assertNotContains(Enchantments::WIND_BURST(), $bookEnchantments);
	}

	public function testLureReducesTheWaitByOneHundredTicksPerLevel() : void{
		$maxRoll = self::createStub(Random::class);
		$maxRoll->method("nextRange")->willReturnCallback(fn(int $min, int $max) : int => $max);
		self::assertSame(600, FishingHook::rollWaitTicks($maxRoll, 0));
		self::assertSame(500, FishingHook::rollWaitTicks($maxRoll, 1));
		self::assertSame(400, FishingHook::rollWaitTicks($maxRoll, 2));
		self::assertSame(300, FishingHook::rollWaitTicks($maxRoll, 3));
		self::assertSame(0, FishingHook::rollWaitTicks($maxRoll, 6));

		$minRoll = self::createStub(Random::class);
		$minRoll->method("nextRange")->willReturnCallback(fn(int $min, int $max) : int => $min);
		self::assertSame(100, FishingHook::rollWaitTicks($minRoll, 0));
		self::assertSame(1, FishingHook::rollWaitTicks($minRoll, 3));
	}

	public function testRainCanSpeedUpTheWaitAfterLureIsApplied() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isRainingAt")->willReturnOnConsecutiveCalls(false, true);
		$player = $this->player($world);
		$world->method("getServer")->willReturn($player->getServer());
		$hook = new FishingHook(new Location(4, 63, 0, $world, 0, 0), $player, 3, 0);
		try{
			$random = self::createStub(Random::class);
			$random->method("nextBoolean")->willReturn(false);
			$random->method("nextBoundedInt")->willReturn(0);
			$random->method("nextRange")->willReturnCallback(fn(int $min, int $max) : int => $max);
			(new \ReflectionProperty(FishingHook::class, "random"))->setValue($hook, $random);
			$tick = new \ReflectionMethod(FishingHook::class, "tickWait");
			$wait = new \ReflectionProperty(FishingHook::class, "waitTicks");
			$tick->invoke($hook, 1);
			self::assertSame(299, $wait->getValue($hook));
			$tick->invoke($hook, 1);
			self::assertSame(297, $wait->getValue($hook));
		}finally{
			$hook->close();
		}
	}

	public function testLuckOfTheSeaChangesLootCategoryWeights() : void{
		self::assertSame(["fish" => 85, "junk" => 10, "treasure" => 5], FishingLoot::getCategoryWeights(0));
		self::assertSame(["fish" => 84, "junk" => 8, "treasure" => 7], FishingLoot::getCategoryWeights(1));
		self::assertSame(["fish" => 83, "junk" => 6, "treasure" => 9], FishingLoot::getCategoryWeights(2));
		self::assertSame(["fish" => 82, "junk" => 4, "treasure" => 11], FishingLoot::getCategoryWeights(3));
	}

	public function testBiomeDependentJunk() : void{
		$random = $this->createMock(Random::class);
		$random->expects(self::exactly(4))->method("nextRange")->willReturnOnConsecutiveCalls(86, 101, 86, 103);
		self::assertSame(VanillaBlocks::LILY_PAD()->asItem()->getTypeId(), FishingLoot::roll($random, BiomeIds::OCEAN, 0)->getTypeId());
		self::assertSame(ItemTypeIds::COCOA_BEANS, FishingLoot::roll($random, BiomeIds::BAMBOO_JUNGLE, 0)->getTypeId());
	}

	public function testTreasureBooksExcludeStructureOnlyEnchantments() : void{
		$random = new Random(21403);
		$books = 0;
		for($i = 0; $i < 300; ++$i){
			$loot = FishingLoot::roll($random, BiomeIds::OCEAN, 85);
			if($loot instanceof EnchantedBook){
				++$books;
				self::assertTrue($loot->hasEnchantments());
				self::assertFalse($loot->hasEnchantment(Enchantments::SOUL_SPEED()));
				self::assertFalse($loot->hasEnchantment(Enchantments::SWIFT_SNEAK()));
				self::assertFalse($loot->hasEnchantment(Enchantments::WIND_BURST()));
			}
		}
		self::assertGreaterThan(0, $books);
	}

	public function testCastCancellationAndSwitchingRods() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$player = $this->player($world);
		$world->method("getServer")->willReturn($player->getServer());
		$list = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$listener = new RegisteredListener(static function(ProjectileLaunchEvent $event) use ($player) : void{
			self::assertSame(FishingRod::getFishingHook($player), $event->getEntity());
			self::assertFalse($player->useHeldItem());
			$event->cancel();
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("cancel fishing"));
		$list->register($listener);
		try{
			self::assertFalse($player->useHeldItem());
			self::assertNull(FishingRod::getFishingHook($player));
		}finally{
			$list->unregister($listener);
		}

		self::assertTrue($player->useHeldItem());
		$hook = FishingRod::getFishingHook($player);
		self::assertNotNull($hook);
		self::assertFalse($hook->canSaveWithChunk());
		$player->getInventory()->setItem(1, VanillaItems::FISHING_ROD());
		self::assertSame($hook, FishingRod::getFishingHook($player));
		$player->getInventory()->setHeldItemIndex(1);
		self::assertNull(FishingRod::getFishingHook($player));
		self::assertTrue($hook->isFlaggedForDespawn());

		self::assertTrue($player->useHeldItem());
		$player->getInventory()->setItemInHand(VanillaItems::FISHING_ROD()->setCustomName("Another rod"));
		self::assertNull(FishingRod::getFishingHook($player));
	}

	public function testOnlyCastingHandCanReel() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$player = $this->player($world);
		$world->method("getServer")->willReturn($player->getServer());
		$player->getOffHandInventory()->setItemInHand(VanillaItems::FISHING_ROD());
		self::assertTrue($player->withInteractionHand(Hand::OFFHAND, $player->useHeldItem(...)));
		$hook = FishingRod::getFishingHook($player);
		self::assertNotNull($hook);
		self::assertSame(Hand::OFFHAND, $hook->getHand());
		self::assertFalse($player->useHeldItem());
		self::assertSame($hook, FishingRod::getFishingHook($player));
		self::assertTrue($player->withInteractionHand(Hand::OFFHAND, $player->useHeldItem(...)));
		self::assertNull(FishingRod::getFishingHook($player));
		self::assertTrue($player->getOffHandInventory()->getItemInHand()->equalsExact(VanillaItems::FISHING_ROD()));
	}

	public function testReelingCanBeCancelledAndDoesNotDuplicateTheCatch() : void{
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlock")->willReturn(VanillaBlocks::WATER());
		$world->expects(self::exactly(2))->method("addEntity")->willReturnCallback(static function(Entity $entity) : void{
			if($entity instanceof ItemEntity){
				self::assertSame(ItemTypeIds::RAW_SALMON, $entity->getItem()->getTypeId());
			}
		});
		$world->expects(self::once())->method("dropExperience")->with(self::anything(), 5)->willReturn([]);

		$player = $this->player($world);
		$world->method("getServer")->willReturn($player->getServer());
		$hook = new FishingHook(new Location(4, 63, 0, $world, 0, 0), $player, 0, 0);
		self::assertTrue($hook->launch());
		(new \ReflectionProperty(FishingHook::class, "biteTicks"))->setValue($hook, 10);
		(new \ReflectionProperty(FishingHook::class, "pendingCatch"))->setValue($hook, VanillaItems::RAW_FISH());
		(new \ReflectionProperty(FishingHook::class, "pendingXp"))->setValue($hook, 2);
		$list = HandlerListManager::global()->getListFor(PlayerFishEvent::class);
		$attempts = 0;
		$handler = static function(PlayerFishEvent $event) use (&$attempts, $player) : void{
			self::assertSame(ItemTypeIds::RAW_FISH, $event->getCaughtItem()?->getTypeId());
			self::assertSame(2, $event->getXpDropAmount());
			self::assertNull($event->getHook()->reel($player));
			if(++$attempts === 1){
				$event->cancel();
			}
			$event->setCaughtItem(VanillaItems::RAW_SALMON());
			$event->setXpDropAmount(5);
		};
		$listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("fishing test"));
		$list->register($listener);
		try{
			self::assertNull($hook->reel($player));
			self::assertFalse($hook->isFlaggedForDespawn());
			self::assertSame(1, $hook->reel($player));
			self::assertTrue($hook->isFlaggedForDespawn());
			self::assertNull($hook->reel($player));
			self::assertSame(2, $attempts);
		}finally{
			$list->unregister($listener);
			$hook->close();
		}
	}
}
