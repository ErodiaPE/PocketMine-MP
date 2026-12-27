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

use function abs;
use function max;

/*
 * Boat steering and paddle timing adapted from Boar via Souhi.
 *
 * MIT License
 *
 * Copyright (c) 2026 oryxel
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */

/** @internal State of a single oar, advanced once per simulation tick. */
final class BoatPaddle{
	private const STROKE_TICKS = 10;
	private const IMPULSE = 0.01375;

	private float $speed = 0.0;
	private float $animationTime = 0.0;
	private int $start = 0;
	private int $lastStart = 0;

	public function stroke(float $input, bool $button, int $tick) : float{
		if(!$button){
			$effort = abs($input) * 3.0;
			if($tick - $this->start >= self::STROKE_TICKS){
				$this->start = $tick;
			}else{
				$effort = max(0.0, $effort - 0.1);
			}
			$this->speed = $input < 0 ? -$effort : $effort;
		}elseif($input === 0.0){
			if($this->start >= 0){
				$this->lastStart = $this->start;
				$this->start = -1;
			}
			$this->speed = $this->speed <= 0.01 ? 0.0 : $this->speed * 0.5;
		}else{
			$freshStroke = $tick - $this->start < self::STROKE_TICKS;
			if($this->start < 0){
				$freshStroke = $tick - $this->lastStart >= self::STROKE_TICKS;
				$this->start = $tick;
			}
			$this->speed = $freshStroke ? 3.0 : max(2.5, $this->speed - 0.05);
		}
		if($this->speed === 0.0){
			$this->start = -1;
			$this->animationTime = 0.0;
		}else{
			$this->animationTime += $this->speed / 20;
		}
		return $this->speed * self::IMPULSE;
	}

	public function getAnimationTime() : float{
		return $this->animationTime;
	}
}
