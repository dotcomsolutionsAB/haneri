# Part Cash on Delivery (Part COD)

**Client guide | Built, not yet live | 30 December 2026**

## What is Part COD?

The customer pays a small part of the order online and the rest to the delivery person when the order arrives.

At checkout, customers will have two choices:

1. **Pay the full amount online**
2. **Part COD:** pay an advance online and the balance on delivery

Full cash on delivery, with no advance, will not be offered.

## Example

All products sell at 50% off MRP by default. The advance is always calculated on the discounted price, not on MRP.

This example uses a 20% advance. You can choose a different percentage.

| | Amount |
|---|---:|
| MRP | ₹16,990 |
| Price after 50% off | **₹8,495** |
| Customer pays online now (20%) | **₹1,699** |
| Customer pays on delivery | **₹6,796** |

If the customer uses a coupon, it is taken off the ₹8,495 first. The advance is then calculated on the reduced price.

## What the customer experiences

1. **Adds products to the cart** and enters the delivery address.
2. **Chooses Part COD** at checkout. The amount to pay now and the amount due on delivery are both shown clearly.
3. **Pays the advance online.** The order is confirmed only after this payment succeeds.
4. **Receives a confirmation** by email and WhatsApp showing the order total, the amount paid and the balance due.
5. **Pays the balance** to the Delhivery delivery person and receives the order.

## What your team does

1. **Checks the new order.** It is marked "Partially paid", with the advance and balance shown.
2. **Books the Delhivery shipment as usual.** The balance to collect is filled in automatically.
3. **Dispatches the order.** Delhivery delivers it and collects the balance.
4. **Receives the money from Delhivery.** Delhivery passes on the collected amount according to its payout schedule.
5. **Marks the balance as received.** The order then changes to "Paid".

"Delivered" and "Paid" are kept separate, because Delhivery collects the money first and pays it to you later.

## When Part COD is available

Customers can choose Part COD only when:

- You have switched Part COD on.
- Every product in the cart allows cash on delivery.
- Delhivery offers cash on delivery at the customer's pincode.
- The order value is within the limits you set.

If any of the last three is not met, the option is greyed out with the reason shown. The customer can still pay the full amount online.

## What you can control

From the admin panel, you will be able to:

- Switch Part COD on or off
- Change the advance percentage
- Set the minimum and maximum order value
- Choose which products allow cash on delivery

Changes apply to new orders only. Existing orders keep their original amounts.

## Common situations

| Situation | What happens |
|---|---|
| The advance payment fails | The order is not confirmed. The customer can try again or pay the full amount online. |
| The customer wants to cancel after paying the advance | They contact your team. Any refund is for the advance only, as nothing else has been paid. |
| The customer refuses the delivery | The order comes back to you and no balance is collected. Your refund policy decides what happens to the advance. |
| The order is delivered but Delhivery has not paid you yet | The order stays "Partially paid" until your team marks the balance as received. |

## Does Delhivery support this?

Yes. Delhivery's guide says the cash collected on delivery "can be equal to or less than the order Invoice value."

Source: [Delhivery: B2C Forward Order Creation, Step 5](https://help.delhivery.com/docs/create-forward-order)

Part COD will work with Delhivery only at first. It will not be available for Shiprocket shipments.

## Decisions needed from you

1. **Advance percentage:** what should customers pay online? We suggest starting with 20%.
2. **Order limits:** what are the minimum and maximum order values for Part COD?
3. **Products:** should all products allow it, or only selected ones?
4. **Refused deliveries:** is the advance refunded in full, refunded in part, or kept? This policy should be shown to customers before they pay.

## To confirm with Delhivery

1. Is cash on delivery active on your account?
2. What does Delhivery charge for collecting cash?
3. What is the maximum amount it will collect on one order?
4. How soon after delivery does it pay you?
5. How is the balance collected when an order is sent in more than one box?

## Next steps

1. You confirm the decisions above.
2. We add the feature to the live website, switched off.
3. We switch it on briefly, place one low-value trial order and check that the correct balance is collected.
4. We switch Part COD on for all customers.
