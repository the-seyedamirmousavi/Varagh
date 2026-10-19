package com.mid.varagh.server;

import org.springframework.boot.SpringApplication;
import org.springframework.boot.autoconfigure.SpringBootApplication;
import org.springframework.boot.context.properties.ConfigurationPropertiesScan;

@SpringBootApplication
@ConfigurationPropertiesScan
public class VaraghServerApplication {
    public static void main(String[] args) {
        SpringApplication.run(VaraghServerApplication.class, args);
    }
}
