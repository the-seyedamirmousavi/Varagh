package com.mid.varagh.server;

import com.mid.varagh.server.sms.SmsSender;
import com.mid.varagh.server.user.OidcAuthService;
import com.nimbusds.jose.JOSEException;
import com.nimbusds.jose.JWSAlgorithm;
import com.nimbusds.jose.JWSHeader;
import com.nimbusds.jose.crypto.RSASSASigner;
import com.nimbusds.jwt.JWTClaimsSet;
import com.nimbusds.jwt.SignedJWT;
import org.springframework.boot.test.context.TestConfiguration;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Primary;
import org.springframework.security.oauth2.jose.jws.SignatureAlgorithm;
import org.springframework.security.oauth2.jwt.JwtValidators;
import org.springframework.security.oauth2.jwt.NimbusJwtDecoder;

import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.NoSuchAlgorithmException;
import java.security.interfaces.RSAPrivateKey;
import java.security.interfaces.RSAPublicKey;
import java.time.Instant;
import java.util.Date;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;

/**
 * Test doubles for the two outside systems the sign-in features talk to: the SMS gateway (codes are
 * captured instead of sent) and the OpenID Connect provider (tokens are signed with a throw-away
 * RSA key that the verifier trusts, so no network is involved).
 */
@TestConfiguration
public class TestIdentity {
    public static final String ISSUER = "https://idp.test";
    private static final Map<String, String> CODES = new ConcurrentHashMap<>();
    private static final KeyPair KEYS;
    /** When set, the SMS "gateway" refuses messages. */
    public static volatile boolean smsDown;

    static {
        try {
            KeyPairGenerator generator = KeyPairGenerator.getInstance("RSA");
            generator.initialize(2048);
            KEYS = generator.generateKeyPair();
        } catch (NoSuchAlgorithmException e) {
            throw new ExceptionInInitializerError(e);
        }
    }

    /** The last code "sent" to this E.164 number. */
    public static String lastCode(String e164) {
        return CODES.get(e164);
    }

    /** An ID token signed by the test provider; [claims] may override or add anything. */
    public static String idToken(String subject, String email, boolean emailVerified, String audience, Map<String, Object> claims) {
        try {
            JWTClaimsSet.Builder builder = new JWTClaimsSet.Builder().issuer(ISSUER).subject(subject).audience(audience)
                    .issueTime(new Date()).expirationTime(Date.from(Instant.now().plusSeconds(300)));
            if (email != null) {
                builder.claim("email", email).claim("email_verified", emailVerified);
            }
            claims.forEach(builder::claim);
            SignedJWT jwt = new SignedJWT(new JWSHeader(JWSAlgorithm.RS256), builder.build());
            jwt.sign(new RSASSASigner((RSAPrivateKey) KEYS.getPrivate()));
            return jwt.serialize();
        } catch (JOSEException e) {
            throw new IllegalStateException(e);
        }
    }

    @Bean
    @Primary
    SmsSender capturingSms() {
        return (phone, code) -> {
            if (smsDown) {
                throw new SmsSender.SmsException("gateway down");
            }
            CODES.put(phone, code);
        };
    }

    @Bean
    @Primary
    OidcAuthService.DecoderFactory testDecoders() {
        return provider -> {
            NimbusJwtDecoder decoder = NimbusJwtDecoder.withPublicKey((RSAPublicKey) KEYS.getPublic())
                    .signatureAlgorithm(SignatureAlgorithm.RS256).build();
            decoder.setJwtValidator(JwtValidators.createDefaultWithIssuer(provider.issuer()));
            return decoder;
        };
    }
}
