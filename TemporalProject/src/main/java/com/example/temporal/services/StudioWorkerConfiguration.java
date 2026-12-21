package com.example.temporal.services;

import org.springframework.beans.factory.annotation.Value;
import org.springframework.boot.autoconfigure.condition.ConditionalOnProperty;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;
import org.springframework.scheduling.concurrent.ThreadPoolTaskScheduler;

@Configuration(proxyBeanMethods = false)
@ConditionalOnProperty(name = "worker.test-auto-approve", havingValue = "false", matchIfMissing = true)
class StudioWorkerConfiguration {
    @Bean(defaultCandidate = false)
    ThreadPoolTaskScheduler studioTaskScheduler(@Value("${worker.concurrency:4}") int workers,
                                               @Value("${worker.preview:false}") boolean preview) {
        if (workers < 1 || workers > 8) throw new IllegalArgumentException("Worker concurrency must be between 1 and 8");
        var scheduler = new ThreadPoolTaskScheduler();
        scheduler.setPoolSize(preview ? 1 : workers);
        scheduler.setThreadNamePrefix("studio-runner-");
        return scheduler;
    }
}
