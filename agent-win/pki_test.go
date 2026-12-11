package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/pem"
	"math/big"
	"net"
	"os"
	"testing"
	"time"
)

func pkiTestCert(t *testing.T, tpl, parent *x509.Certificate, pub any, signer *ecdsa.PrivateKey) *x509.Certificate {
	t.Helper()
	der, err := x509.CreateCertificate(rand.Reader, tpl, parent, pub, signer)
	if err != nil {
		t.Fatal(err)
	}
	c, err := x509.ParseCertificate(der)
	if err != nil {
		t.Fatal(err)
	}
	return c
}

func TestPkiVerifyAndInstall(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	now := time.Now()
	rk, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	rt := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "Root"}, NotBefore: now.Add(-time.Hour), NotAfter: now.Add(time.Hour),
		IsCA: true, BasicConstraintsValid: true, KeyUsage: x509.KeyUsageCertSign}
	root := pkiTestCert(t, rt, rt, &rk.PublicKey, rk)
	ik, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	it := &x509.Certificate{SerialNumber: big.NewInt(2), Subject: pkix.Name{CommonName: "Inter"}, NotBefore: now.Add(-time.Hour), NotAfter: now.Add(time.Hour),
		IsCA: true, BasicConstraintsValid: true, KeyUsage: x509.KeyUsageCertSign}
	inter := pkiTestCert(t, it, root, &ik.PublicKey, rk)
	lk, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	lt := &x509.Certificate{SerialNumber: big.NewInt(3), NotBefore: now.Add(-time.Hour), NotAfter: now.Add(time.Hour),
		IPAddresses: []net.IP{net.ParseIP("192.0.2.10")}, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}}
	leaf := pkiTestCert(t, lt, inter, &lk.PublicKey, ik)
	raw := [][]byte{leaf.Raw, inter.Raw}

	if err := pkiVerify(root, "192.0.2.10", raw); err != nil {
		t.Fatalf("goed certificaat afgekeurd: %v", err)
	}
	if pkiVerify(root, "192.0.2.11", raw) == nil {
		t.Fatal("ander IP-adres goedgekeurd")
	}
	if pkiVerify(root, "192.0.2.10", raw[:1]) == nil {
		t.Fatal("zonder tussencertificaat goedgekeurd")
	}
	sum := sha256.Sum256(root.Raw)
	fp := hex.EncodeToString(sum[:])
	if pkiTLS("192.0.2.10", "ca:"+fp) != nil {
		t.Fatal("zonder root toch ca:-controle")
	}
	// De root komt binnen; daarna geldt ca: alleen met de juiste vingerafdruk
	pkiHandle(string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: root.Raw})), nil, "")
	if pkiTLS("192.0.2.10", "ca:"+fp) == nil {
		t.Fatal("root niet gebruikt")
	}
	if pkiTLS("192.0.2.10", "ca:"+hex.EncodeToString(make([]byte, 32))) != nil {
		t.Fatal("andere vingerafdruk toch gebruikt")
	}
	if !specRe.MatchString("ca:" + fp + ";sha256//AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=") {
		t.Fatal("ca:-controle niet herkend")
	}
	// Terugval: met de vingerafdruk van het certificaat van RzSense gaat het toch (en de agent meldt fail)
	pin := spkiPin(&lk.PublicKey)
	cfg := pkiTLS("192.0.2.99", "ca:"+fp+";sha256//"+pin)
	if err := cfg.VerifyPeerCertificate(raw, nil); err != nil || readState("pki.ca") != "fail" {
		t.Fatalf("terugval werkt niet: %v %q", err, readState("pki.ca"))
	}
	if err := pkiTLS("192.0.2.10", "ca:"+fp).VerifyPeerCertificate(raw, nil); err != nil || readState("pki.ca") != "ok" {
		t.Fatalf("controle met de root: %v %q", err, readState("pki.ca"))
	}

	// Clientcertificaat: sleutel en aanvraag, dan alleen het certificaat dat bij die sleutel hoort
	c := &Config{Key: "x"}
	pkiHandle("", &pkiWant{CN: "rzsense-agent-7"}, "")
	rep := pkiReport(c)
	if rep["key"] == "" || rep["csr"] == "" {
		t.Fatalf("geen aanvraag: %v", rep)
	}
	blk, _ := pem.Decode([]byte(rep["csr"].(string)))
	csr, err := x509.ParseCertificateRequest(blk.Bytes)
	if err != nil || csr.Subject.CommonName != "rzsense-agent-7" || csr.CheckSignature() != nil || spkiPin(csr.PublicKey) != rep["key"] {
		t.Fatalf("aanvraag klopt niet: %v", err)
	}
	other, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	bad := pkiTestCert(t, &x509.Certificate{SerialNumber: big.NewInt(4), NotBefore: now, NotAfter: now.Add(time.Hour)}, inter, &other.PublicKey, ik)
	if pkiInstall(string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: bad.Raw}))) == nil {
		t.Fatal("certificaat van een andere sleutel geïnstalleerd")
	}
	good := pkiTestCert(t, &x509.Certificate{SerialNumber: big.NewInt(5), Subject: pkix.Name{CommonName: "rzsense-agent-7"}, NotBefore: now, NotAfter: now.Add(time.Hour),
		ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageClientAuth}}, inter, csr.PublicKey, ik)
	pkiHandle("", nil, string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: good.Raw}))+string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: inter.Raw})))
	if _, err := os.Stat(pkiPath("client.key")); err != nil {
		t.Fatal("clientcertificaat niet geïnstalleerd")
	}
	rep = pkiReport(c)
	gs := sha256.Sum256(good.Raw)
	if rep["cert_fp"] != hex.EncodeToString(gs[:]) || rep["key"] != "" {
		t.Fatalf("rapport na installeren: %v", rep)
	}
	if cc, _ := pkiClientCert(nil); len(cc.Certificate) != 2 {
		t.Fatalf("clientcertificaat voor de handdruk: %d delen", len(cc.Certificate))
	}
}
