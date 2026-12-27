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

use pocketmine\block\Anvil;
use pocketmine\block\inventory\AnvilInventory;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\AnvilRecipe;
use pocketmine\event\player\PlayerExperienceChangeEvent;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;
use pocketmine\utils\Utils;
use pocketmine\world\sound\AnvilBreakSound;
use pocketmine\world\sound\AnvilUseSound;

final class AnvilTransaction extends TwoInputTransaction{
	private int $levelCost = 0;

	public function __construct(Player $source, private readonly AnvilInventory $anvil, private readonly ?string $name){
		parent::__construct($source);
	}

	public function getLevelCost() : int{
		return $this->levelCost;
	}

	public function validate() : void{
		$this->levelCost = $this->validateRecipe();
		if($this->source->hasFiniteResources() && ($this->levelCost >= 40 || $this->source->getXpManager()->getXpLevel() < $this->levelCost)){
			throw new TransactionValidationException("Anvil operation is too expensive");
		}
	}

	private function validateRecipe() : int{
		$this->validateWindow($this->anvil, Anvil::class);
		$input = $this->anvil->getItem(AnvilInventory::SLOT_INPUT);
		$material = $this->anvil->getItem(AnvilInventory::SLOT_MATERIAL);
		$recipe = AnvilRecipe::calculate($input, $material, $this->name);
		if($recipe === null){
			throw new TransactionValidationException("Invalid anvil inputs");
		}

		$remaining = [AnvilInventory::SLOT_INPUT => VanillaItems::AIR()];
		if($recipe->materialCount !== 0){
			$remaining[AnvilInventory::SLOT_MATERIAL] = $material->setCount($material->getCount() - $recipe->materialCount);
		}
		$this->validateResult($this->anvil, $remaining, $recipe->result);
		return $recipe->levelCost;
	}

	protected function prepareActions() : void{
		parent::prepareActions();
		if($this->source->hasFiniteResources()){
			$xp = $this->source->getXpManager();
			$level = $xp->getXpLevel();
			$payment = new PlayerExperienceChangeEvent($this->source, $level, $xp->getXpProgress(), $level - $this->levelCost, null);
			$payment->call();
			if($payment->isCancelled()){
				throw new TransactionCancelledException("Anvil XP payment cancelled");
			}
			// Never roll back an independent XP change made by a plugin.
			if($this->validateRecipe() !== $this->levelCost || $xp->getXpLevel() !== $level){
				throw new TransactionValidationException("Anvil cost or XP changed during payment");
			}
			$this->checkSourceSlots();
			$xp->setXpAndProgressNoEvent($payment->getNewLevel() ?? $level, $payment->getNewProgress() ?? $xp->getXpProgress());
		}
	}

	public function execute() : void{
		parent::execute();

		$pos = $this->anvil->getHolder();
		if(!$pos->isValid() || !$pos->getWorld()->isInLoadedTerrain($pos)){
			return;
		}
		$world = $pos->getWorld();
		$block = $world->getBlock($pos);
		if(!$block instanceof Anvil){
			return;
		}
		if($this->source->hasFiniteResources() && Utils::getRandomFloat() < 0.12){
			if($block->getDamage() === Anvil::VERY_DAMAGED){
				$world->setBlock($pos, VanillaBlocks::AIR());
				$world->addSound($pos, new AnvilBreakSound());
				return;
			}
			$world->setBlock($pos, $block->setDamage($block->getDamage() + 1));
		}
		$world->addSound($pos, new AnvilUseSound());
	}
}
