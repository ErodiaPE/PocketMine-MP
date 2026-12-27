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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Boat as BoatEntity;
use pocketmine\entity\ChestBoat;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\player\Player;
use pocketmine\PlayerStubTrait;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class BoatTest extends TestCase{
	use PlayerStubTrait;

	private World&MockObject $world;
	/** @var list<Block> */
	private array $blocks = [];
	/** @var list<Entity> */
	private array $spawned = [];

	protected function setUp() : void{
		Timings::init();
		$this->world = self::createMock(World::class);
		$this->world->method("getServer")->willReturn(self::createStub(Server::class));
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isInWorld")->willReturn(true);
		$this->world->method("isChunkLoaded")->willReturnCallback(static fn(int $x, int $z) : bool => $x === 0 && $z === 0);
		$this->world->method("addEntity")->willReturnCallback(function(Entity $entity) : void{
			$this->spawned[] = $entity;
		});
		$this->world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) : Block{
			foreach($this->blocks as $block){
				if($block->getPosition()->equals(new Vector3($x, $y, $z))){
					return $block;
				}
			}
			$air = VanillaBlocks::AIR();
			$air->position($this->world, $x, $y, $z);
			return $air;
		});
		$this->world->method("getCollisionBlocks")->willReturnCallback(function(AxisAlignedBB $bounds, bool $targetFirst) : array{
			$colliding = [];
			foreach($this->blocks as $block){
				if($block->collidesWithBB($bounds)){
					if($targetFirst){
						return [$block];
					}
					$colliding[] = $block;
				}
			}
			return $colliding;
		});
	}

	protected function tearDown() : void{
		foreach($this->spawned as $entity){
			$entity->close();
		}
	}

	private function setBlock(Block $block, int $x, int $y, int $z) : Block{
		$block->position($this->world, $x, $y, $z);
		$this->blocks[] = $block;
		return $block;
	}

	private function createPlayer(Vector3 $eye) : Player&Stub{
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getEyePos")->willReturn($eye);
		$player->method("getLocation")->willReturn(new Location($eye->x, $eye->y - 1.62, $eye->z, $this->world, 30, 0));
		$player->method("canInteract")->willReturnCallback(static fn(Vector3 $pos, float $reach) : bool => $eye->distanceSquared($pos) <= $reach ** 2);
		return $player;
	}

	public function testAllVariants() : void{
		$typeIds = [];
		foreach(BoatType::cases() as $type){
			foreach([false, true] as $chest){
				$item = $type->asItem($chest);
				self::assertSame($type, $item->getType());
				self::assertSame($chest, $item->hasChest());
				self::assertArrayNotHasKey($item->getTypeId(), $typeIds);
				$typeIds[$item->getTypeId()] = true;
			}
		}
		self::assertCount(22, $typeIds);
	}

	public function testAirUsePlacesNamedChestRaftOnWater() : void{
		$this->setBlock(VanillaBlocks::WATER(), 8, 63, 8);
		$item = BoatType::BAMBOO->asItem(true)->setCustomName("Ferry")->setCount(2);
		$returnedItems = [];
		$player = $this->createPlayer(new Vector3(8.5, 66, 8.5));

		self::assertSame(ItemUseResult::SUCCESS, $item->onClickAir($player, new Vector3(0, -1, 0), $returnedItems));
		self::assertSame(1, $item->getCount());
		self::assertSame([], $returnedItems);
		self::assertCount(1, $this->spawned);
		$entity = $this->spawned[0];
		self::assertInstanceOf(ChestBoat::class, $entity);
		self::assertSame("Ferry", $entity->getNameTag());
		self::assertEqualsWithDelta(64.0, $entity->getPosition()->y, 0.00001);
		self::assertSame(120.0, $entity->getLocation()->yaw);
	}

	public function testCustomItemDataSurvivesPlacementAndReload() : void{
		$this->setBlock(VanillaBlocks::WATER(), 8, 63, 8);
		$original = BoatType::OAK->asItem()->setCustomName("Ferry")->setLore(["Item data survives placement"]);
		$original->getNamedTag()->setString("testPluginData", "marker");
		$returnedItems = [];
		self::assertSame(ItemUseResult::SUCCESS, (clone $original)->onClickAir($this->createPlayer(new Vector3(8.5, 66, 8.5)), new Vector3(0, -1, 0), $returnedItems));
		$boat = $this->spawned[0];
		self::assertInstanceOf(BoatEntity::class, $boat);
		self::assertTrue($boat->getBoatItem()->equalsExact($original));

		$loaded = new BoatEntity($boat->getLocation(), $boat->saveNBT());
		self::assertTrue($loaded->getBoatItem()->equalsExact($original));
		$loaded->setNameTag("");
		self::assertFalse($loaded->getBoatItem()->hasCustomName());
	}

	public function testBlockUsePlacesBoatOnGround() : void{
		$ground = $this->setBlock(VanillaBlocks::STONE(), 8, 63, 8);
		$above = $this->setBlock(VanillaBlocks::AIR(), 8, 64, 8);
		$item = BoatType::SPRUCE->asItem();
		$returnedItems = [];
		$player = $this->createPlayer(new Vector3(8.5, 66, 8.5));

		self::assertSame(ItemUseResult::SUCCESS, $item->onInteractBlock($player, $above, $ground, Facing::UP, new Vector3(0.5, 1, 0.5), $returnedItems));
		self::assertSame(0, $item->getCount());
		self::assertCount(1, $this->spawned);
		self::assertSame(BoatEntity::class, $this->spawned[0]::class);
		self::assertSame(64.0, $this->spawned[0]->getPosition()->y);
	}

	public function testSurvivalPlacementRequiresTheOriginalItemInHand() : void{
		$this->setBlock(VanillaBlocks::WATER(), 8, 63, 8);
		$player = $this->createPlayer(new Vector3(8.5, 66, 8.5));
		$player->method("hasFiniteResources")->willReturn(true);
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$inventory = new PlayerInventory($player);
		$player->method("getInventory")->willReturn($inventory);
		$item = BoatType::OAK->asItem();
		$returnedItems = [];
		$inventory->setItemInHand(VanillaItems::BOOK());
		self::assertSame(ItemUseResult::FAIL, $item->onClickAir($player, new Vector3(0, -1, 0), $returnedItems));
		self::assertSame(1, $item->getCount());
		self::assertSame([], $this->spawned);

		$inventory->setItemInHand($item);
		self::assertSame(ItemUseResult::SUCCESS, $item->onClickAir($player, new Vector3(0, -1, 0), $returnedItems));
		self::assertCount(1, $this->spawned);
		self::assertSame(0, $item->getCount());
	}

	public function testOffHandPlacementChecksTheInteractingHand() : void{
		$this->setBlock(VanillaBlocks::WATER(), 8, 63, 8);
		$player = $this->createPlayer(new Vector3(8.5, 66, 8.5));
		$player->method("hasFiniteResources")->willReturn(true);
		$player->method("getInteractionHand")->willReturn(Hand::OFFHAND);
		$server = self::createStub(Server::class);
		$server->method("getExperiments")->willReturn(new BedrockExperiments([BedrockExperiments::OFFHAND_PARITY => true], self::createStub(\Logger::class)));
		$player->method("getServer")->willReturn($server);
		$offHand = new PlayerOffHandInventory($player);
		$player->method("getOffHandInventory")->willReturn($offHand);
		$item = BoatType::CHERRY->asItem(true);
		$offHand->setItemInHand($item);
		$returnedItems = [];
		self::assertSame(ItemUseResult::SUCCESS, $item->onClickAir($player, new Vector3(0, -1, 0), $returnedItems));
		self::assertCount(1, $this->spawned);
		self::assertInstanceOf(ChestBoat::class, $this->spawned[0]);
		self::assertSame(0, $item->getCount());
	}

	public function testBlockedTargetDoesNotDeductItem() : void{
		$water = $this->setBlock(VanillaBlocks::WATER(), 8, 63, 8);
		$above = $this->setBlock(VanillaBlocks::AIR(), 8, 64, 8);
		$this->setBlock(VanillaBlocks::STONE(), 8, 65, 8);
		$item = BoatType::OAK->asItem();
		$returnedItems = [];

		self::assertSame(ItemUseResult::FAIL, $item->onInteractBlock($this->createPlayer(new Vector3(8.5, 67, 8.5)), $above, $water, Facing::UP, new Vector3(0.5, 1, 0.5), $returnedItems));
		self::assertSame(1, $item->getCount());
		self::assertSame([], $this->spawned);
	}

	public function testEntityOverlapDoesNotDeductItem() : void{
		$this->setBlock(VanillaBlocks::WATER(), 8, 63, 8);
		$this->world->method("getNearbyEntities")->willReturn([self::createPlayerStub()]);
		$item = BoatType::OAK->asItem();
		$returnedItems = [];

		self::assertSame(ItemUseResult::FAIL, $item->onClickAir($this->createPlayer(new Vector3(8.5, 66, 8.5)), new Vector3(0, -1, 0), $returnedItems));
		self::assertSame(1, $item->getCount());
		self::assertSame([], $this->spawned);
	}

	public function testUnloadedHullChunkDoesNotDeductItem() : void{
		$this->setBlock(VanillaBlocks::WATER(), 15, 63, 8);
		$item = BoatType::OAK->asItem();
		$returnedItems = [];

		self::assertSame(ItemUseResult::FAIL, $item->onClickAir($this->createPlayer(new Vector3(15.5, 66, 8.5)), new Vector3(0, -1, 0), $returnedItems));
		self::assertSame(1, $item->getCount());
		self::assertSame([], $this->spawned);
	}

	public function testWaterBeyondReachDoesNotDeductItem() : void{
		$this->setBlock(VanillaBlocks::WATER(), 8, 63, 8);
		$item = BoatType::OAK->asItem();
		$returnedItems = [];

		self::assertSame(ItemUseResult::FAIL, $item->onClickAir($this->createPlayer(new Vector3(8.5, 70, 8.5)), new Vector3(0, -4, 0), $returnedItems));
		self::assertSame(1, $item->getCount());
		self::assertSame([], $this->spawned);
	}
}
