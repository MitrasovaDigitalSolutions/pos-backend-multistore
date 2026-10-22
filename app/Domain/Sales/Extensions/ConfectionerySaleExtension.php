<?php

namespace App\Domain\Sales\Extensions;

/**
 * Confectionery sale behavior inherits retail standard checkout.
 * Raw materials are already prevented at product level; finished garments are checked out as standard products.
 */
class ConfectionerySaleExtension extends RetailSaleExtension
{
    // Inherits standard retail stock deduction and validation.
}
