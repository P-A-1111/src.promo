package main

import (
	"net/http/httptest"
	"net/url"
	"testing"
)

func TestCharsetMarkerOK(t *testing.T) {
	name, value := charsetMarker("pt")
	r := httptest.NewRequest("GET", "/search?q=t%C3%AAnis&"+name+"="+url.QueryEscape(value), nil)
	if got := fixSearchCharset(r); got != "tênis" {
		t.Fatalf("got %q", got)
	}
	if r.URL.Query().Has(name) {
		t.Fatal("marker not stripped")
	}
}

func TestCharsetMarkerBrokenRepairs(t *testing.T) {
	// "tênis" submitted as UTF-8 bytes decoded as Latin-1: tÃªnis
	r := httptest.NewRequest("GET", "/search?q="+url.QueryEscape("tÃªnis")+"&__mk_pt=broken", nil)
	if got := fixSearchCharset(r); got != "tênis" {
		t.Fatalf("got %q", got)
	}
}

func TestCharsetNoMarkerUntouched(t *testing.T) {
	r := httptest.NewRequest("GET", "/search?q=phone", nil)
	if got := fixSearchCharset(r); got != "phone" {
		t.Fatalf("got %q", got)
	}
}
