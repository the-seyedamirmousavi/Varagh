package com.mid.varagh.server;

import org.springframework.boot.autoconfigure.condition.ConditionalOnProperty;
import org.springframework.boot.autoconfigure.flyway.FlywayMigrationStrategy;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;

/** Only for the fast dev loop (-Dvaragh.test.jdbcUrl): a reused database starts from a clean schema. */
@Configuration
@ConditionalOnProperty("varagh.test.cleanSchema")
class CleanSchemaOnStart {

    @Bean
    FlywayMigrationStrategy cleanThenMigrate() {
        return flyway -> {
            org.flywaydb.core.Flyway cleaning = org.flywaydb.core.Flyway.configure()
                    .configuration(flyway.getConfiguration()).cleanDisabled(false).load();
            cleaning.clean();
            cleaning.migrate();
        };
    }
}
