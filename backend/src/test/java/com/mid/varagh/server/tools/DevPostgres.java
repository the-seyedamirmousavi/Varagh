package com.mid.varagh.server.tools;

import io.zonky.test.db.postgres.embedded.EmbeddedPostgres;

import java.nio.file.Path;

/**
 * Optional helper for fast local test loops: starts one long-lived embedded PostgreSQL so test runs
 * skip the ~2 minute initdb. Then run the tests with
 * {@code -Dvaragh.test.jdbcUrl=jdbc:postgresql://localhost:54329/postgres?user=postgres}.
 * Arguments: [port] [dataDirectory]; a custom directory keeps a local development database across restarts.
 * The test profile cleans and re-migrates the schema every time a Spring context starts.
 */
public final class DevPostgres {
    private DevPostgres() {
    }

    public static void main(String[] args) throws Exception {
        int port = args.length > 0 ? Integer.parseInt(args[0]) : 54329;
        Path dataDir = args.length > 1 ? Path.of(args[1]) : Path.of("target", "dev-pg");
        try (EmbeddedPostgres pg = EmbeddedPostgres.builder().setPort(port)
                .setDataDirectory(dataDir).setCleanDataDirectory(false).start()) {
            System.out.println("READY " + pg.getJdbcUrl("postgres", "postgres"));
            Thread.currentThread().join();
        }
    }
}
