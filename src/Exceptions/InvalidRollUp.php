<?php

namespace Rushing\Commerce\Exceptions;

/**
 * A Quote line whose `rollsInto` breaks a roll-up rule (ADR-0006, CONTEXT.md "Roll-up"). Each rule has its own
 * subclass: {@see RollUpTargetMissing}, {@see RollUpNested}, {@see RollUpCurrencyMismatch},
 * {@see RollUpTaxCodeMismatch}. Catch this to catch any of them, or {@see InvalidQuote} for any quote that cannot be
 * built.
 */
abstract class InvalidRollUp extends InvalidQuote {}
