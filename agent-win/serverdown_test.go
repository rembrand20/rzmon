package main

import (
	"errors"
	"fmt"
	"net"
	"syscall"
	"testing"
)

// 0.45.3: RzSense zelf weg (503, time-out, geweigerd) is iets anders dan een fout van de Go-agent zelf
func TestServerDown(t *testing.T) {
	if !serverDown(&resp{Code: 503}, nil) || !serverDown(&resp{Code: 502}, nil) || serverDown(&resp{Code: 500}, nil) || serverDown(&resp{Code: 200}, nil) {
		t.Fatal("HTTP-codes: alleen 502-504 is RzSense weg")
	}
	if !serverDown(nil, fmt.Errorf("post: %w", syscall.ECONNREFUSED)) || serverDown(nil, errors.New("x509: certificate signed by unknown authority")) {
		t.Fatal("geweigerd is RzSense weg, een certificaatfout niet")
	}
	if !serverDown(nil, &net.DNSError{Err: "i/o timeout", IsTimeout: true}) || serverDown(nil, &net.DNSError{Err: "no such host", IsNotFound: true}) {
		t.Fatal("een time-out is RzSense weg, een onbekende naam niet")
	}
}

// 0.51.0: ook geen route naar RzSense of een afgebroken antwoord is RzSense weg
func TestServerDownMore(t *testing.T) {
	if !serverDown(nil, fmt.Errorf("dial: %w", syscall.EHOSTUNREACH)) || !serverDown(nil, fmt.Errorf("dial: %w", syscall.ENETUNREACH)) {
		t.Fatal("geen route: RzSense weg")
	}
}
