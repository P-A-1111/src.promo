import { loadWhop } from "@whop/elements";
import { Checkout, CheckoutElement, WhopElements } from "@whop/elements-react";

// Official Whop Elements checkout (docs.whop.com/elements/latest/checkout/overview).
// checkoutConfiguration = ch_... id created on the server; returnUrl after payment.
export default function SrcWhopCheckout({ checkoutConfiguration, offerId }: { checkoutConfiguration: string; offerId: number }) {
  return (
    <WhopElements elements={loadWhop()} appearance={{ theme: { appearance: "dark", accentColor: "gray", grayColor: "gray" } }}>
      <Checkout
        checkoutConfiguration={checkoutConfiguration}
        metadata={{ offer_id: String(offerId), source: "src.promo" }}
        returnUrl="https://src.promo/account"
      >
        <CheckoutElement />
      </Checkout>
    </WhopElements>
  );
}
