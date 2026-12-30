package main

import (
	"strings"
	"testing"
)

func strptr(s string) *string { return &s }

func TestProductSchemaAvailabilityAndRating(t *testing.T) {
	base := ssrOffer{ID: 1, Title: "Widget", Merchant: "Store", Price: 10, Currency: "USD", URL: "https://src.promo/offer/1-widget"}

	// No feed-stated stock/rating: neither is invented.
	s := productSchema(base, nil)
	if strings.Contains(s, "availability") || strings.Contains(s, "aggregateRating") {
		t.Fatalf("invented availability/rating: %s", s)
	}
	if !strings.Contains(s, `"price":"10.00"`) || !strings.Contains(s, `"priceCurrency":"USD"`) {
		t.Fatalf("price missing: %s", s)
	}

	// Feed-stated in stock appears.
	o := base
	o.Availability = strptr("in_stock")
	if s := productSchema(o, nil); !strings.Contains(s, `"availability":"https://schema.org/InStock"`) {
		t.Fatalf("availability missing: %s", s)
	}

	// Store positive-feedback % is not product stars.
	o = base
	o.Rating = &struct {
		Label   string  `json:"label"`
		Quality float64 `json:"quality"`
		Kind    string  `json:"kind"`
		Count   int     `json:"count"`
		Reviews int     `json:"reviews"`
	}{Label: "98%", Kind: "store"}
	if s := productSchema(o, nil); strings.Contains(s, "aggregateRating") {
		t.Fatalf("store rating became aggregateRating: %s", s)
	}

	// Product rating without a real count is not rich-result valid.
	o.Rating.Label = "4.8/5"
	o.Rating.Kind = "product"
	if s := productSchema(o, nil); strings.Contains(s, "aggregateRating") {
		t.Fatalf("rating without count became aggregateRating: %s", s)
	}
	o.Rating.Count = 441
	s = productSchema(o, nil)
	if !strings.Contains(s, `"aggregateRating"`) || !strings.Contains(s, `"ratingValue":"4.8"`) || !strings.Contains(s, `"bestRating":"5"`) || !strings.Contains(s, `"ratingCount":441`) {
		t.Fatalf("product rating missing: %s", s)
	}
}

func TestProductSchemaShippingIdentifiersImage(t *testing.T) {
	o := ssrOffer{ID: 9, Title: "Console", Merchant: "Store", Price: 100, Currency: "BRL",
		URL: "https://src.promo/offer/9", Image: "https://static.palv.org/shop/x.png", Country: "BR",
		Specs: map[string]string{"GTIN": "4006381333931", "MPN": "CFI-2000", "SKU ID": "ABC-1",
			"Shipping cost": "0", "Shipping currency": "BRL", "Condition": "New"}}
	s := productSchema(o, nil)
	for _, want := range []string{`"gtin":"4006381333931"`, `"mpn":"CFI-2000"`, `"sku":"ABC-1"`,
		`"shippingDetails"`, `"addressCountry":"BR"`, `"itemCondition":"https://schema.org/NewCondition"`,
		`output=webp`} {
		if !strings.Contains(s, want) {
			t.Fatalf("missing %s in %s", want, s)
		}
	}
}

func TestProductSchemaMerchantFields(t *testing.T) {
	// Invalid GTIN checksum and placeholder category are omitted.
	o := ssrOffer{ID: 2, Title: "Widget", Merchant: "Store", Price: 10, Currency: "USD",
		URL: "https://src.promo/offer/2", Category: "general",
		Specs: map[string]string{"GTIN": "7891234567890", "Brand": "Acme"}}
	s := productSchema(o, nil)
	if strings.Contains(s, `"gtin"`) || strings.Contains(s, `"category"`) {
		t.Fatalf("invalid gtin/category emitted: %s", s)
	}
	if !strings.Contains(s, `"brand":{"@type":"Brand","name":"Acme"}`) {
		t.Fatalf("spec brand missing: %s", s)
	}

	// Feed-stated AliExpress-style shipping parses rate, destination, time.
	o = ssrOffer{ID: 3, Title: "Widget", Merchant: "AliExpress", Price: 10, Currency: "USD",
		URL: "https://src.promo/offer/3", Country: "global",
		Category: "Home & Garden, Furniture / Home Storage",
		Specs:    map[string]string{"Shipping": "Shipping to BR: USD 6.18, est. 5 days", "Availability": "in_stock"}}
	s = productSchema(o, nil)
	for _, want := range []string{`"shippingDetails"`, `"value":"6.18"`, `"addressCountry":"BR"`,
		`"deliveryTime"`, `"minValue":5`, `"availability":"https://schema.org/InStock"`,
		`"category":"Home and Garden \u003e Furniture \u003e Home Storage"`} {
		if !strings.Contains(s, want) {
			t.Fatalf("missing %s in %s", want, s)
		}
	}

	// Free shipping stated by the feed, destination from offer country.
	o.Specs = map[string]string{"Shipping": "Free shipping"}
	o.Country = "BR"
	o.Currency = "BRL"
	s = productSchema(o, nil)
	if !strings.Contains(s, `"value":"0.00"`) || !strings.Contains(s, `"addressCountry":"BR"`) {
		t.Fatalf("free shipping missing: %s", s)
	}

	// SRC Selected: published delivery window and return fees, no rate claim.
	o = ssrOffer{ID: 84098, Title: "Brush", Merchant: "SRC", Price: 12.99, Currency: "USD",
		URL: "https://src.promo/offer/84098", IsSrcStore: true, Country: "US"}
	s = productSchema(o, nil)
	for _, want := range []string{`"shippingDetails"`, `"addressCountry":"US"`, `"minValue":3`, `"maxValue":8`,
		`"hasMerchantReturnPolicy"`, `"returnFees":"https://schema.org/ReturnShippingFees"`, `"merchantReturnDays":14`} {
		if !strings.Contains(s, want) {
			t.Fatalf("missing %s in %s", want, s)
		}
	}
	if strings.Contains(s, "shippingRate") {
		t.Fatalf("unpublished SRC shipping rate claimed: %s", s)
	}

	// No feed data: shipping/returns are not invented for affiliates.
	o = ssrOffer{ID: 4, Title: "Widget", Merchant: "Store", Price: 10, Currency: "USD", URL: "https://src.promo/offer/4"}
	s = productSchema(o, nil)
	if strings.Contains(s, "shippingDetails") || strings.Contains(s, "hasMerchantReturnPolicy") {
		t.Fatalf("invented shipping/returns: %s", s)
	}
}
