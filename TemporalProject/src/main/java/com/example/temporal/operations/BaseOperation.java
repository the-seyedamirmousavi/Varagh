package com.example.temporal.operation;

import lombok.Getter;
import java.util.concurrent.TimeUnit;

@Getter
public abstract class BaseOperation implements Operation {

    private long startTime;
    private long endTime;
    private long duration;

    private OperationStatus status = OperationStatus.READY;

    private Throwable error;

    protected abstract void execute();

    @Override
    public final void process() {

        startTime = System.currentTimeMillis();
        endTime = 0;
        duration = 0;
        error = null;

        long startNano = System.nanoTime();

        status = OperationStatus.RUNNING;

        try {

            execute();

            status = OperationStatus.COMPLETED;

        } catch (RuntimeException | Error e) {

            error = e;
            status = OperationStatus.FAILED;

            throw e;

        } finally {

            endTime = System.currentTimeMillis();

            duration = TimeUnit.NANOSECONDS.toMillis(
                    System.nanoTime() - startNano
            );
        }
    }
}