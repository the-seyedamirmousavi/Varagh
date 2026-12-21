package com.example.temporal.operations;

import java.util.function.IntConsumer;

public interface Operation {

    void process();

    default void process(IntConsumer listener) {
        process();
    }

    default String getName() {
        return getClass().getSimpleName();
    }
}