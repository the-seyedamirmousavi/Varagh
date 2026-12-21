package com.example.temporal.operations;

import lombok.Getter;
import lombok.AccessLevel;
import lombok.extern.slf4j.Slf4j;

import java.util.concurrent.TimeUnit;
import java.util.function.IntConsumer;

@Getter
@Slf4j
public abstract class BaseOperation implements Operation {

    private final String stage;
    private final int version;
    protected final String language;

    protected BaseOperation(String stage, int version, String language) {
        if (stage == null || !stage.matches("[A-Z][A-Z_0-9]*") || version < 1)
            throw new IllegalArgumentException("Stage and positive process version required");
        if (language == null || !language.matches("[a-zA-Z]{2,3}([-_]([a-zA-Z]{2}|[0-9]{3}))?"))
            throw new IllegalArgumentException("Output language required for " + stage);
        this.stage = stage;
        this.version = version;
        String[] parts = language.split("[-_]");
        this.language = parts[0].toLowerCase(java.util.Locale.ROOT)
                + (parts.length == 2 ? "-" + parts[1].toUpperCase(java.util.Locale.ROOT) : "");
    }

    /** Returns true when the stored signature belongs to an older operation version. */
    public final boolean signatureIsOutdated(int signedVersion) {
        return signedVersion < version;
    }

    private volatile long startTime;
    private volatile long endTime;
    private volatile long duration;

    private volatile int progress;

    private volatile OperationStatus status =
            OperationStatus.READY;

    private volatile Throwable error;

    @Getter(AccessLevel.NONE)
    private IntConsumer progressListener = value -> {};

    protected abstract void execute();

    @Override
    public final void process() {
        process(value -> {});
    }

    @Override
    public final void process(IntConsumer listener) {

        this.progressListener = listener;

        startTime = System.currentTimeMillis();
        endTime = 0;
        duration = 0;
        progress = 0;
        error = null;

        long startNano = System.nanoTime();

        status = OperationStatus.RUNNING;
        log.info("Operation started | operation={} | progress=0%", getName());

        try {

            execute();

            progress = 100;

        } catch (RuntimeException | Error e) {

            error = e;
            throw e;

        } finally {

            endTime = System.currentTimeMillis();

            duration = TimeUnit.NANOSECONDS.toMillis(
                    System.nanoTime() - startNano
            );

            status = error == null
                    ? OperationStatus.COMPLETED
                    : OperationStatus.FAILED;

            progressListener = value -> {};
            if (error == null) {
                log.info("Operation finished | operation={} | progress=100% | elapsedMs={}", getName(), duration);
            } else {
                log.warn("Operation failed | operation={} | progress={}% | elapsedMs={} | errorType={}",
                        getName(), progress, duration, error.getClass().getSimpleName());
            }
        }
    }

    protected final void reportProgress(int value) {

        if (value < 0 || value > 100) {
            throw new IllegalArgumentException(
                    "Progress must be between 0 and 100"
            );
        }

        if (value <= progress) {
            return;
        }

        progress = value;

        if (value < 100) {
            log.info("Operation progress | operation={} | progress={}%", getName(), value);
        }
        progressListener.accept(value);
    }
}
