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

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\utils\BoatMovement;
use pocketmine\item\BoatType;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\CorrectPlayerMovePredictionPacket;
use pocketmine\network\mcpe\protocol\InteractPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\SetActorLinkPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityLink;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputVehicleInfo;
use pocketmine\network\mcpe\protocol\types\PlayMode;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;
use function array_values;
use function spl_object_id;
use const NAN;

final class BoatRidingTest extends TestCase{
	private World $world;
	private Location $location;

	/** @var list<Boat> */
	private array $boats = [];

	/** @var list<array{int, int, int}> */
	private array $links = [];
	/** @var list<array{bool, bool}> */
	private array $linkFlags = [];
	/** @var list<CorrectPlayerMovePredictionPacket> */
	private array $corrections = [];
	/** @var array<int, Vector3> */
	private array $seats = [];
	/** @var array<int, Vector3> */
	private array $riderPositions = [];

	protected function setUp() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("getServer")->willReturn(self::createStub(Server::class));
		$world->method("isLoaded")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$world->method("getBlockAt")->willReturnCallback(static function(int $x, int $y, int $z) use ($world) : Block{
			$block = $y === 64 ? VanillaBlocks::WATER()->setStill() : VanillaBlocks::AIR();
			$block->position($world, $x, $y, $z);
			return $block;
		});
		$world->method("getBlockCollisionBoxes")->willReturn([new AxisAlignedBB(4, 64, -2, 5, 68, 3)]);
		$this->world = $world;
		$this->location = new Location(0.5, 65, 0.5, $world, 0, 0);
	}

	protected function tearDown() : void{
		foreach($this->boats as $boat){
			$boat->close();
		}
	}

	private function createRider() : Player&Stub{
		$session = self::createStub(NetworkSession::class);
		$session->method("isConnected")->willReturn(true);
		$session->method("sendDataPacket")->willReturnCallback(function(ClientboundPacket $packet) : bool{
			if($packet instanceof SetActorLinkPacket){
				$link = $packet->link;
				$this->links[] = [$link->fromActorUniqueId, $link->toActorUniqueId, $link->type];
				$this->linkFlags[] = [$link->immediate, $link->causedByRider];
			}elseif($packet instanceof CorrectPlayerMovePredictionPacket){
				$this->corrections[] = $packet;
			}
			return true;
		});

		$player = self::createStub(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, new \PrefixedLogger(self::createStub(\Logger::class), "test"));
		$player->method("getId")->willReturn(Entity::nextRuntimeId());
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getPosition")->willReturn($this->location);
		$player->method("getLocation")->willReturn($this->location);
		$player->method("getEyePos")->willReturn($this->location->add(0, 1, 0));
		$player->method("getSize")->willReturn(new EntitySizeInfo(1.8, 0.6));
		$player->method("getNetworkSession")->willReturn($session);
		$player->method("handleMovement")->willReturnCallback(static function() : void{
			self::fail("A mounted player cannot move independently of the hull");
		});
		$player->method("isConnected")->willReturn(true);
		$player->method("isAlive")->willReturn(true);
		$player->method("canInteract")->willReturn(true);
		$vehicle = null;
		$player->method("getVehicle")->willReturnCallback(static function() use (&$vehicle) : ?Boat{
			return $vehicle;
		});
		$id = $player->getId();
		$player->method("setVehicle")->willReturnCallback(function(?Boat $newVehicle, ?Vector3 $seat = null) use (&$vehicle, $id) : void{
			$vehicle = $newVehicle;
			if($seat !== null){
				$this->seats[$id] = $seat;
			}
		});
		$player->method("moveWithVehicle")->willReturnCallback(function(Vector3 $position) use ($id) : void{
			$this->riderPositions[$id] = $position;
		});
		return $player;
	}

	private function input(int $tick, int $vehicleId, ?Vector3 $prediction = null, float $forward = 1.0, ?int $paddle = null) : PlayerAuthInputPacket{
		$flags = new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS);
		if($paddle !== null){
			$flags->set($paddle, true);
		}
		return PlayerAuthInputPacket::create(
			position: $prediction ?? $this->location->asVector3(),
			pitch: 0,
			yaw: 0,
			headYaw: 0,
			moveVecX: 0,
			moveVecZ: $forward,
			inputFlags: $flags,
			inputMode: $paddle === null ? InputMode::MOUSE_KEYBOARD : InputMode::TOUCHSCREEN,
			playMode: PlayMode::NORMAL,
			interactionMode: $paddle === null ? InteractionMode::CROSSHAIR : InteractionMode::CLASSIC,
			interactRotation: new Vector2(0, 0),
			tick: $tick,
			delta: Vector3::zero(),
			itemInteractionData: null,
			itemStackRequest: null,
			blockActions: null,
			vehicleInfo: new PlayerAuthInputVehicleInfo(new Vector2(0, 0), $vehicleId),
			analogMoveVecX: 0,
			analogMoveVecZ: 1,
			cameraOrientation: new Vector3(0, 0, 1),
			rawMove: new Vector2(0, 1),
		);
	}

	public function testVehiclePredictionNeverBecomesAnOnFootMove() : void{
		$player = $this->createRider();
		$boat = $this->boats[] = new Boat($this->location);
		self::assertTrue($boat->onInteract($player, Vector3::zero()));
		$handler = new InGamePacketHandler($player, $player->getNetworkSession(), self::createStub(InventoryManager::class));
		$prediction = new Vector3(30, 75, 12);
		for($tick = 1; $tick <= 8; ++$tick){
			self::assertTrue($handler->handlePlayerAuthInput($this->input($tick, $boat->getId(), $prediction)));
		}
		self::assertTrue($boat->getPosition()->equals($this->location));
		$boat->onUpdate(1);
		self::assertEqualsWithDelta(0.5 + 2 * 2.9 * 0.01375 * 0.9, $boat->getPosition()->x, 0.00001);
		self::assertCount(1, $this->corrections);
		$correction = $this->corrections[0];
		self::assertSame(CorrectPlayerMovePredictionPacket::PREDICTION_TYPE_VEHICLE, $correction->getPredictionType());
		self::assertSame(8, $correction->getTick());
		self::assertTrue($correction->getPosition()->equals($boat->getOffsetPosition($boat->getPosition())));
		$leave = new InteractPacket();
		$leave->action = InteractPacket::ACTION_LEAVE_VEHICLE;
		$leave->targetActorRuntimeId = $boat->getId();
		self::assertTrue($handler->handleInteract($leave));
		self::assertNull($player->getVehicle());
		$handler->forceMoveSync = true;
		self::assertTrue($handler->handlePlayerAuthInput($this->input(9, $boat->getId(), $this->location->add(0, 1.62, 0))));
		self::assertTrue($handler->forceMoveSync);
	}

	public function testHullStopsAtWallAndFloatsOnWater() : void{
		$boat = $this->boats[] = new Boat($this->location);
		$driver = $this->createRider();
		self::assertTrue($boat->onInteract($driver, Vector3::zero()));
		for($tick = 1; $tick <= 75; ++$tick){
			$boat->acceptInput($driver, $this->input($tick, $boat->getId()));
			$boat->onUpdate($tick);
		}
		self::assertEqualsWithDelta(4.0, $boat->getBoundingBox()->maxX, 0.00001);
		self::assertEqualsWithDelta(65.0, $boat->getOffsetPosition($boat->getPosition())->y, 0.002);
		self::assertEqualsWithDelta(0.0, $boat->getMotion()->x, 0.00001);
	}

	public function testPaddleDirectionReverseAndInvalidInput() : void{
		foreach([PlayerAuthInputFlags::PADDLING_LEFT => 1, PlayerAuthInputFlags::PADDLING_RIGHT => -1] as $paddle => $direction){
			$movement = new BoatMovement();
			self::assertTrue($movement->acceptInput(23, $this->input(1, 23, paddle: $paddle)));
			$velocity = $movement->steer(Vector3::zero(), 0, 0.9, true);
			self::assertGreaterThan(0.0, $velocity->x);
			self::assertGreaterThan(0.0, $direction * $movement->getAngularVelocity());
		}
		$movement = new BoatMovement();
		self::assertFalse($movement->acceptInput(23, $this->input(1, 23, forward: NAN)));
		self::assertTrue($movement->acceptInput(23, $this->input(1, 23, forward: -1.0)));
		self::assertLessThan(0.0, $movement->steer(Vector3::zero(), 0, 0.9, true)->x);
		self::assertSame(0.0, $movement->steer(Vector3::zero(), 0, 0.9, true)->x);
	}

	public function testPredictingDriverDoesNotReceiveObserverMovement() : void{
		$boat = $this->boats[] = new Boat($this->location);
		$driver = $this->createRider();
		$viewer = $this->createRider();
		self::assertTrue($boat->onInteract($driver, Vector3::zero()));
		$viewers = new \ReflectionProperty(Entity::class, "hasSpawned");
		$viewers->setValue($boat, [spl_object_id($driver) => $driver, spl_object_id($viewer) => $viewer]);
		$movementViewers = new \ReflectionMethod(Boat::class, "getMovementViewers");
		try{
			self::assertTrue($boat->acceptInput($driver, $this->input(1, $boat->getId())));
			self::assertSame([spl_object_id($viewer) => $viewer], $movementViewers->invoke($boat));
		}finally{
			$viewers->setValue($boat, []);
		}
	}

	public function testDismountPromotesPassengerAndUpdatesLinks() : void{
		$boat = $this->boats[] = new Boat($this->location);
		$driver = $this->createRider();
		$passenger = $this->createRider();
		$thirdPlayer = $this->createRider();

		self::assertTrue($boat->onInteract($driver, Vector3::zero()));
		self::assertTrue($boat->onInteract($passenger, Vector3::zero()));
		self::assertFalse($boat->onInteract($thirdPlayer, Vector3::zero()));
		self::assertSame($driver, $boat->getDriver());
		self::assertSame([$driver, $passenger], array_values($boat->getPassengers()));
		self::assertSame($boat, $driver->getVehicle());
		self::assertSame($boat, $passenger->getVehicle());
		self::assertNull($thirdPlayer->getVehicle());
		self::assertContains([$boat->getId(), $driver->getId(), EntityLink::TYPE_RIDER], $this->links);
		self::assertContains([$boat->getId(), $passenger->getId(), EntityLink::TYPE_PASSENGER], $this->links);
		self::assertSame([[false, true], [false, true]], $this->linkFlags);

		$this->links = [];
		$this->linkFlags = [];
		$boat->removePassenger($driver);
		self::assertNull($driver->getVehicle());
		self::assertSame($passenger, $boat->getDriver());
		self::assertSame([$passenger], array_values($boat->getPassengers()));
		self::assertSame($boat, $passenger->getVehicle());
		self::assertContains([$boat->getId(), $driver->getId(), EntityLink::TYPE_REMOVE], $this->links);
		self::assertContains([$boat->getId(), $passenger->getId(), EntityLink::TYPE_RIDER], $this->links);
		self::assertSame([[false, false], [false, false]], $this->linkFlags);

		$this->links = [];
		$boat->close();
		self::assertNull($passenger->getVehicle());
		self::assertNull($boat->getDriver());
		self::assertSame([], $boat->getPassengers());
		self::assertContains([$boat->getId(), $passenger->getId(), EntityLink::TYPE_REMOVE], $this->links);
	}

	public function testObserverReceivesThePassengerLinkWhenBothActorsAreVisible() : void{
		$boat = $this->boats[] = new Boat($this->location);
		$driver = $this->createRider();
		$observer = $this->createRider();
		$key = spl_object_id($observer);
		$driver->method("getViewers")->willReturn([$key => $observer]);

		self::assertTrue($boat->onInteract($driver, Vector3::zero()));
		$this->links = $this->linkFlags = [];
		$boat->sendPassengerLink($observer, $driver);
		self::assertSame([], $this->links);

		$viewers = new \ReflectionProperty(Entity::class, "hasSpawned");
		$viewers->setValue($boat, [$key => $observer]);
		try{
			$boat->sendPassengerLink($observer, $driver);
			self::assertSame([[$boat->getId(), $driver->getId(), EntityLink::TYPE_RIDER]], $this->links);
			self::assertSame([[true, false]], $this->linkFlags);
		}finally{
			$viewers->setValue($boat, []);
		}
	}

	public function testOnlyCurrentDriverCanSendFreshInputForTheBoat() : void{
		$boat = $this->boats[] = new Boat($this->location);
		$driver = $this->createRider();
		$passenger = $this->createRider();
		self::assertTrue($boat->onInteract($driver, Vector3::zero()));
		self::assertTrue($boat->onInteract($passenger, Vector3::zero()));

		$input = $this->input(10, $boat->getId());
		self::assertFalse($boat->acceptInput($passenger, $input));
		self::assertFalse($boat->acceptInput($driver, $this->input(10, $boat->getId() + 1)));
		self::assertTrue($boat->acceptInput($driver, $input));
		self::assertFalse($boat->acceptInput($driver, $input));
		self::assertFalse($boat->acceptInput($driver, $this->input(9, $boat->getId())));
		self::assertTrue($boat->acceptInput($driver, $this->input(11, $boat->getId())));

		$boat->removePassenger($driver, false);
		self::assertFalse($boat->acceptInput($driver, $this->input(12, $boat->getId())));
		self::assertTrue($boat->acceptInput($passenger, $this->input(1, $boat->getId())));
	}

	public function testChestBoatCanOnlySeatTheDriver() : void{
		$boat = $this->boats[] = new ChestBoat($this->location);
		$driver = $this->createRider();
		$otherPlayer = $this->createRider();
		self::assertTrue($boat->onInteract($driver, Vector3::zero()));
		self::assertFalse($boat->onInteract($otherPlayer, Vector3::zero()));
		self::assertSame([$driver], array_values($boat->getPassengers()));
		self::assertNull($otherPlayer->getVehicle());
	}

	public function testSeatOffsetsMatchTheHullYawAndWorldFootHeight() : void{
		$location = new Location(0.5, 65, 0.5, $this->world, 90, 0);
		foreach([false, true] as $hasChest){
			foreach([BoatType::OAK, BoatType::BAMBOO] as $type){
				$boat = $this->boats[] = $hasChest ? new ChestBoat($location, boatType: $type) : new Boat($location, boatType: $type);
				$driver = $this->createRider();
				self::assertTrue($boat->onInteract($driver, Vector3::zero()));
				$seatY = $type === BoatType::OAK ? -0.2 : 0.1;
				$this->assertRiderSeat($driver, $hasChest ? 0.2 : 0.0, $seatY);
				if(!$hasChest){
					$passenger = $this->createRider();
					self::assertTrue($boat->onInteract($passenger, Vector3::zero()));
					$this->assertRiderSeat($driver, 0.2, $seatY);
					$this->assertRiderSeat($passenger, -0.6, $seatY);
					$boat->removePassenger($driver, false);
					$this->assertRiderSeat($passenger, 0.0, $seatY);
				}
			}
		}
	}

	private function assertRiderSeat(Player $player, float $seatX, float $seatY) : void{
		$seat = $this->seats[$player->getId()];
		self::assertSame($seatX, $seat->x);
		self::assertSame($seatY, $seat->y);
		self::assertEqualsWithDelta(0.0, $seat->z, 0.00001);
		$position = $this->riderPositions[$player->getId()];
		self::assertEqualsWithDelta(0.5, $position->x, 0.00001);
		self::assertEqualsWithDelta(65 + $seatY - 0.025, $position->y, 0.00001);
		self::assertEqualsWithDelta(0.5 + $seatX, $position->z, 0.00001);
	}

	public function testSavedBoatKeepsItsTypeWithoutSavingRiders() : void{
		$boat = $this->boats[] = new Boat($this->location, boatType: BoatType::SPRUCE);
		$emptyBoatNbt = $boat->saveNBT();
		$driver = $this->createRider();
		self::assertTrue($boat->onInteract($driver, Vector3::zero()));

		$mountedBoatNbt = $boat->saveNBT();
		self::assertTrue($emptyBoatNbt->equals($mountedBoatNbt));
		$restored = EntityFactory::getInstance()->createFromData($this->world, $mountedBoatNbt);
		self::assertInstanceOf(Boat::class, $restored);
		$this->boats[] = $restored;
		self::assertSame(BoatType::SPRUCE, $restored->getBoatType());
		self::assertSame([], $restored->getPassengers());
		self::assertNull($restored->getDriver());
		self::assertSame($boat, $driver->getVehicle());
	}
}
