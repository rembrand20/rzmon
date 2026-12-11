package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/base64"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
)

// 0.54.0 (RzSense 1.421.0): RzPKI, net als de Linux-agent 1.132.0.
//   - "ca:<sha256>" in de controle van een adres: het certificaat van RzSense controleren met de root van RzPKI
//     (pki-ca.pem in de datamap, uit een versleuteld antwoord; alleen gebruikt als de vingerafdruk klopt). Staan er
//     vingerafdrukken achter, dan zijn dat de terugval; de agent meldt dan "fail".
//   - clientcertificaat (mTLS): RzSense vraagt om een sleutel (pki_want); de agent maakt die zelf (EC P-256, verlaat de
//     server nooit) met een aanvraag (CSR), en installeert het certificaat (pki_cert) alleen als het bij die sleutel hoort.

var pkiCNRe = regexp.MustCompile(`^rzsense-agent-[0-9]{1,10}$`)

// pkiAltDir: op Linux de sleutelmap van de bash-agent (daar kan zijn root al staan); alleen lezen
var pkiAltDir string

type pkiWant struct {
	CN string `json:"cn"`
}

func pkiPath(name string) string { return filepath.Join(dataDir(), name) }

// pkiRoot: de root van RzPKI en zijn vingerafdruk (hex van de DER), of nil
func pkiRoot() (*x509.Certificate, string) {
	for _, f := range []string{pkiPath("pki-ca.pem"), filepath.Join(pkiAltDir, "pki-ca.pem")} {
		if f == "pki-ca.pem" {
			continue
		}
		b, err := os.ReadFile(f)
		if err != nil {
			continue
		}
		blk, _ := pem.Decode(b)
		if blk == nil || blk.Type != "CERTIFICATE" {
			continue
		}
		c, err := x509.ParseCertificate(blk.Bytes)
		if err != nil || !c.IsCA {
			continue
		}
		sum := sha256.Sum256(c.Raw)
		return c, hex.EncodeToString(sum[:])
	}
	return nil, ""
}

// pkiSplit: "ca:<fp>;sha256//A;sha256//B" → fp en de vingerafdrukken (base64)
func pkiSplit(spec string) (string, []string) {
	ca := ""
	var pins []string
	for _, p := range strings.Split(spec, ";") {
		p = strings.TrimSpace(p)
		if v, ok := strings.CutPrefix(p, "ca:"); ok {
			ca = v
		} else if v, ok := strings.CutPrefix(p, "sha256//"); ok && v != "" {
			pins = append(pins, v)
		}
	}
	return ca, pins
}

var pkiMu sync.Mutex

// pkiNote: hoe de controle met de root ging (ok of fail), voor het volgende rapport
func pkiNote(v string) {
	pkiMu.Lock()
	defer pkiMu.Unlock()
	if readState("pki.ca") != v {
		writeState("pki.ca", v)
	}
}

// pkiVerify: het certificaat van RzSense controleren met de root (via het meegestuurde tussencertificaat), op naam of IP
func pkiVerify(root *x509.Certificate, host string, raw [][]byte) error {
	if len(raw) == 0 {
		return errors.New("geen certificaat")
	}
	leaf, err := x509.ParseCertificate(raw[0])
	if err != nil {
		return err
	}
	roots, inter := x509.NewCertPool(), x509.NewCertPool()
	roots.AddCert(root)
	for _, r := range raw[1:] {
		if c, err := x509.ParseCertificate(r); err == nil {
			inter.AddCert(c)
		}
	}
	_, err = leaf.Verify(x509.VerifyOptions{Roots: roots, Intermediates: inter, DNSName: strings.Trim(host, "[]"),
		KeyUsages: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}})
	return err
}

// pkiClientCert: het clientcertificaat voor de handdruk (leeg als er geen is)
func pkiClientCert(*tls.CertificateRequestInfo) (*tls.Certificate, error) {
	crt, err1 := os.ReadFile(pkiPath("client.crt"))
	key, err2 := os.ReadFile(pkiPath("client.key"))
	if err1 != nil || err2 != nil {
		return &tls.Certificate{}, nil
	}
	c, err := tls.X509KeyPair(crt, key)
	if err != nil {
		return &tls.Certificate{}, nil
	}
	return &c, nil
}

// pkiTLS: de TLS-instellingen voor "ca:…" (nil = deze controle geldt niet: geen ca: of de root ontbreekt / klopt niet)
func pkiTLS(host, spec string) *tls.Config {
	ca, pins := pkiSplit(spec)
	if ca == "" {
		return nil
	}
	root, fp := pkiRoot()
	if root == nil || fp != ca {
		return nil
	}
	return &tls.Config{
		MinVersion:           tls.VersionTLS12,
		InsecureSkipVerify:   true, // vervangen door de controle hieronder: met de root van RzPKI, anders de terugval
		GetClientCertificate: pkiClientCert,
		VerifyPeerCertificate: func(raw [][]byte, _ [][]*x509.Certificate) error {
			err := pkiVerify(root, host, raw)
			if err == nil {
				pkiNote("ok")
				return nil
			}
			pkiNote("fail")
			if len(pins) > 0 && pinMatch(raw, pins) {
				logf("Certificaat van RzSense niet te controleren met de root van RzPKI (%v); terugval op de vingerafdruk", err)
				return nil
			}
			return err
		},
	}
}

// pinMatch: past een van de certificaten bij een van de vingerafdrukken?
func pinMatch(raw [][]byte, wants []string) bool {
	for _, c := range raw {
		cert, err := x509.ParseCertificate(c)
		if err != nil {
			continue
		}
		sum := sha256.Sum256(cert.RawSubjectPublicKeyInfo)
		got := base64.StdEncoding.EncodeToString(sum[:])
		for _, want := range wants {
			if got == want {
				return true
			}
		}
	}
	return false
}

func spkiPin(pub any) string {
	der, err := x509.MarshalPKIXPublicKey(pub)
	if err != nil {
		return ""
	}
	sum := sha256.Sum256(der)
	return base64.StdEncoding.EncodeToString(sum[:])
}

func readKey(name string) *ecdsa.PrivateKey {
	b, err := os.ReadFile(pkiPath(name))
	if err != nil {
		return nil
	}
	blk, _ := pem.Decode(b)
	if blk == nil {
		return nil
	}
	k, err := x509.ParsePKCS8PrivateKey(blk.Bytes)
	if err != nil {
		return nil
	}
	ek, _ := k.(*ecdsa.PrivateKey)
	return ek
}

// pkiReport: wat de agent over RzPKI meldt (alleen met een eigen sleutel: het rapport is dan versleuteld)
func pkiReport(c *Config) map[string]any {
	if c.Key == "" {
		return nil
	}
	st := readState("pki.ca")
	if st != "ok" && st != "fail" {
		st = "none"
	}
	_, caFp := pkiRoot()
	out := map[string]any{"v": 1, "ca": st, "ca_fp": caFp, "cert_fp": "", "key": "", "csr": ""}
	if b, err := os.ReadFile(pkiPath("client.crt")); err == nil {
		if blk, _ := pem.Decode(b); blk != nil {
			sum := sha256.Sum256(blk.Bytes)
			out["cert_fp"] = hex.EncodeToString(sum[:])
		}
	}
	if k := readKey("client.key.new"); k != nil {
		if csr, err := os.ReadFile(pkiPath("client.csr")); err == nil {
			out["key"] = spkiPin(&k.PublicKey)
			out["csr"] = string(csr)
		}
	}
	return out
}

// pkiHandle: wat RzSense terugstuurt (alleen uit een versleuteld antwoord van de eigen RzSense)
func pkiHandle(ca string, want *pkiWant, cert string) {
	if ca != "" {
		if blk, _ := pem.Decode([]byte(ca)); blk != nil && blk.Type == "CERTIFICATE" {
			if c, err := x509.ParseCertificate(blk.Bytes); err == nil && c.IsCA {
				if writeFileAtomic(pkiPath("pki-ca.pem"), pem.EncodeToMemory(blk), 0o644) == nil {
					logf("Root van RzPKI ontvangen")
				}
			}
		}
	}
	if want != nil && pkiCNRe.MatchString(want.CN) && readKey("client.key.new") == nil {
		if err := pkiNewKey(want.CN); err != nil {
			logf("Clientcertificaat (RzPKI): sleutel maken mislukt: %v", err)
		} else {
			logf("Clientcertificaat (RzPKI): sleutel en aanvraag gemaakt voor %s", want.CN)
		}
	}
	if cert != "" {
		if err := pkiInstall(cert); err != nil {
			logf("Clientcertificaat van RzPKI niet geïnstalleerd: %v", err)
		} else {
			logf("Clientcertificaat van RzPKI geïnstalleerd")
		}
	}
}

func pkiNewKey(cn string) error {
	k, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return err
	}
	der, err := x509.MarshalPKCS8PrivateKey(k)
	if err != nil {
		return err
	}
	csr, err := x509.CreateCertificateRequest(rand.Reader, &x509.CertificateRequest{Subject: pkix.Name{CommonName: cn}, SignatureAlgorithm: x509.ECDSAWithSHA256}, k)
	if err != nil {
		return err
	}
	if err := writeFileAtomic(pkiPath("client.key.new"), pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der}), 0o600); err != nil {
		return err
	}
	return writeFileAtomic(pkiPath("client.csr"), pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE REQUEST", Bytes: csr}), 0o600)
}

// pkiInstall: het certificaat (met keten) alleen als het bij de wachtende sleutel hoort
func pkiInstall(chain string) error {
	k := readKey("client.key.new")
	if k == nil {
		return errors.New("geen wachtende sleutel")
	}
	blk, _ := pem.Decode([]byte(chain))
	if blk == nil || blk.Type != "CERTIFICATE" {
		return errors.New("geen certificaat")
	}
	c, err := x509.ParseCertificate(blk.Bytes)
	if err != nil {
		return err
	}
	pub, ok := c.PublicKey.(*ecdsa.PublicKey)
	if !ok || !pub.Equal(&k.PublicKey) {
		return errors.New("hoort niet bij de sleutel van deze server")
	}
	if err := writeFileAtomic(pkiPath("client.crt.tmp"), []byte(chain), 0o600); err != nil {
		return err
	}
	if err := os.Rename(pkiPath("client.key.new"), pkiPath("client.key")); err != nil {
		return err
	}
	if err := os.Rename(pkiPath("client.crt.tmp"), pkiPath("client.crt")); err != nil {
		return err
	}
	_ = os.Remove(pkiPath("client.csr"))
	return nil
}

func writeFileAtomic(path string, b []byte, mode os.FileMode) error {
	tmp := path + ".rz"
	if err := os.WriteFile(tmp, b, mode); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}
