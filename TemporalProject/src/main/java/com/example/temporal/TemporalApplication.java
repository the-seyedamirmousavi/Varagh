package com.example.temporal;

import org.springframework.boot.SpringApplication;
import org.springframework.boot.autoconfigure.SpringBootApplication;
import org.springframework.scheduling.annotation.EnableScheduling;

@SpringBootApplication
@EnableScheduling
public class TemporalApplication {
    public static void main(String[] args) {
        SpringApplication.run(TemporalApplication.class, args);
    }
}
