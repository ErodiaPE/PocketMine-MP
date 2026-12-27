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

use pocketmine\block\Grindstone;
use pocketmine\block\inventory\GrindstoneInventory;
use pocketmine\crafting\GrindstoneRecipe;
use pocketmine\player\Player;
use function intdiv;
use function mt_rand;

final class GrindstoneTransaction extends TwoInputTransaction{

	private int $experience = 0;

	public function __construct(Player $source, private readonly GrindstoneInventory $grindstone){
		parent::__construct($source);
	}

	public function validate() : void{
		$this->validateWindow($this->grindstone, Grindstone::class);
		$first = $this->grindstone->getItem(GrindstoneInventory::SLOT_INPUT);
		$second = $this->grindstone->getItem(GrindstoneInventory::SLOT_ADDITIONAL);
		$recipe = GrindstoneRecipe::calculate($first, $second);
		if($recipe === null){
			throw new TransactionValidationException("Invalid grindstone inputs");
		}
		[$result, $experience] = $recipe;

		$remainingInputs = [];
		foreach([$first, $second] as $slot => $input){
			if(!$input->isNull()){
				$remainingInputs[$slot] = $input->setCount($input->getCount() - 1);
			}
		}

		$this->validateResult($this->grindstone, $remainingInputs, $result);
		$this->experience = $experience;
	}

	public function execute() : void{
		parent::execute();
		if($this->experience > 0 && $this->source->hasFiniteResources()){
			$holder = $this->grindstone->getHolder();
			if($holder->isValid()){
				$holder->getWorld()->dropExperience($holder->add(0.5, 0.5, 0.5), mt_rand(intdiv($this->experience + 1, 2), $this->experience));
			}
		}
	}
}
