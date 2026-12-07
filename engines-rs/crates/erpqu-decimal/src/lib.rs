//! Exact 128-bit Fixed-Point Financial & Multi-UoM Quantity Math for ErpQu.
//! Prevents floating-point rounding drift across wholesale discount strata, VAT, and FIFO layers.

use rust_decimal::{Decimal, RoundingStrategy};
use rust_decimal_macros::dec;
use serde::{Deserialize, Serialize};
use thiserror::Error;

#[derive(Debug, Error)]
pub enum MathError {
    #[error("Invalid decimal representation: {0}")]
    InvalidDecimal(String),
    #[error("Conversion factor must be strictly positive, got {0}")]
    NonPositiveConversionFactor(Decimal),
    #[error("Discount percentage out of [0, 100] bounds: {0}")]
    InvalidDiscountPercentage(Decimal),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub struct MultiTierDiscount {
    pub disc_1_pct: Decimal,
    pub disc_2_pct: Decimal,
    pub disc_amount: Decimal,
}

/// Converts transaction quantity into Base UoM quantity (6 decimal places precision).
pub fn to_base_qty(tx_qty: Decimal, conversion_factor: Decimal) -> Result<Decimal, MathError> {
    if conversion_factor <= Decimal::ZERO {
        return Err(MathError::NonPositiveConversionFactor(conversion_factor));
    }
    Ok((tx_qty * conversion_factor)
        .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero))
}

/// Computes wholesale net line amount after cascading strata discounts (e.g. 5% + 2% + Rp cut).
pub fn compute_cascading_net_amount(
    qty: Decimal,
    unit_price: Decimal,
    discount: MultiTierDiscount,
) -> Result<Decimal, MathError> {
    let hundred = dec!(100);
    if discount.disc_1_pct < Decimal::ZERO
        || discount.disc_1_pct > hundred
        || discount.disc_2_pct < Decimal::ZERO
        || discount.disc_2_pct > hundred
    {
        return Err(MathError::InvalidDiscountPercentage(
            discount.disc_1_pct.max(discount.disc_2_pct),
        ));
    }

    let gross = qty * unit_price;
    let after_d1 = gross * ((hundred - discount.disc_1_pct) / hundred);
    let after_d2 = after_d1 * ((hundred - discount.disc_2_pct) / hundred);
    let net = (after_d2 - discount.disc_amount).max(Decimal::ZERO);

    Ok(net.round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero))
}
