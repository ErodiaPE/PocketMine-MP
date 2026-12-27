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

namespace pocketmine\entity\utils;

use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\CorrectPlayerMovePredictionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use function abs;
use function cos;
use function deg2rad;
use function fmod;
use function is_finite;
use function max;
use function min;
use function sin;
use function sqrt;

/**
 * @internal Controls and client prediction for the current driver. A burst of inputs
 * replaces the pending controls without adding more physics steps.
 */
final class BoatMovement{
	private BoatPaddle $left;
	private BoatPaddle $right;
	private int $ticks = 0;
	private int $lastInputTick = -1;
	private int $lastInputStep = -4;
	private float $leftInput = 0.0;
	private float $rightInput = 0.0;
	private bool $buttons = false;
	private float $angularVelocity = 0.0;
	private ?Vector3 $predictedPosition = null;
	private float $predictedYaw = 0.0;
	private int $lastCorrection = -5;

	public function __construct(){
		$this->left = new BoatPaddle();
		$this->right = new BoatPaddle();
	}

	public function acceptInput(int $boatId, PlayerAuthInputPacket $packet) : bool{
		$info = $packet->getVehicleInfo();
		if($info === null || $info->getPredictedVehicleActorUniqueId() !== $boatId || $packet->getTick() <= $this->lastInputTick){
			return false;
		}
		$position = $packet->getPosition();
		$rotation = $info->getVehicleRotation();
		$x = $packet->getMoveVecX();
		$z = $packet->getMoveVecZ();
		foreach([$x, $z, $position->x, $position->y, $position->z, $rotation->x, $rotation->y] as $value){
			if(!is_finite($value)){
				return false;
			}
		}
		$flags = $packet->getInputFlags();
		$this->buttons = $packet->getInputMode() === InputMode::TOUCHSCREEN && $packet->getInteractionMode() === InteractionMode::CLASSIC;
		if($this->buttons){
			$this->leftInput = $flags->get(PlayerAuthInputFlags::PADDLING_LEFT) ? 1.0 : 0.0;
			$this->rightInput = $flags->get(PlayerAuthInputFlags::PADDLING_RIGHT) ? 1.0 : 0.0;
		}else{
			$x = max(-1.0, min(1.0, $x));
			$z = $flags->get(PlayerAuthInputFlags::UP) ? 1.0 : max(-1.0, min(1.0, $z));
			$effort = sqrt($x * $x + $z * $z);
			if($z < 0){
				$effort *= -0.15;
				$x = -$x;
			}
			$this->leftInput = $effort * (1 - max(0.0, $x));
			$this->rightInput = $effort * (1 + min(0.0, $x));
		}
		$this->predictedPosition = clone $position;
		$this->predictedYaw = $rotation->y;
		$this->lastInputTick = $packet->getTick();
		$this->lastInputStep = $this->ticks;
		return true;
	}

	public function isPredicting() : bool{
		return $this->ticks - $this->lastInputStep <= 3;
	}

	public function getAngularVelocity() : float{ return $this->angularVelocity; }

	public function steer(Vector3 $velocity, float $yaw, float $friction, bool $canRow) : Vector3{
		$left = $this->left->stroke($this->leftInput, $this->buttons, $this->ticks);
		$right = $this->right->stroke($this->rightInput, $this->buttons, $this->ticks);
		++$this->ticks;
		$this->leftInput = $this->rightInput = 0.0;

		$x = $velocity->x * $friction;
		$z = $velocity->z * $friction;
		$thrust = $canRow ? $left + $right : 0.0;
		$turn = $canRow ? ($left - $right) * 30.0 : 0.0;
		if($turn !== 0.0 && $x * $x + $z * $z < 0.01){
			$thrust *= $friction;
			$turn *= 1.6;
		}
		$this->angularVelocity = ($this->angularVelocity * $friction + $turn) * $friction;
		$heading = deg2rad($yaw + $this->angularVelocity);
		return new Vector3(
			($x + cos($heading) * $thrust) * $friction,
			$velocity->y,
			($z + sin($heading) * $thrust) * $friction
		);
	}

	public function getLeftPaddleTime() : float{ return $this->left->getAnimationTime(); }

	public function getRightPaddleTime() : float{ return $this->right->getAnimationTime(); }

	public function checkPrediction(Vector3 $position, Vector3 $motion, float $yaw, bool $onGround) : ?CorrectPlayerMovePredictionPacket{
		$predicted = $this->predictedPosition;
		$this->predictedPosition = null;
		if($predicted === null || $this->ticks - $this->lastCorrection < 5){
			return null;
		}
		// Allow small differences such as the random bobbing of the client's hull.
		$turn = abs(fmod($this->predictedYaw - $yaw, 360.0));
		if($predicted->distanceSquared($position) <= 0.25 && min($turn, 360.0 - $turn) <= 10.0){
			return null;
		}
		$this->lastCorrection = $this->ticks;
		return CorrectPlayerMovePredictionPacket::create(
			$position, $motion, $onGround, $this->lastInputTick,
			CorrectPlayerMovePredictionPacket::PREDICTION_TYPE_VEHICLE, new Vector2(0, $yaw), $this->angularVelocity
		);
	}
}
