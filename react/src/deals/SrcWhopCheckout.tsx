import { loadWhop } from "@whop/elements";
import { Checkout, CheckoutElement, WhopElements } from "@whop/elements-react";

// Checkout oficial Whop Elements (docs.whop.com/elements/latest/checkout/overview).
// checkoutConfiguration = id ch_... criado no servidor; returnUrl pos-pagamento.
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
