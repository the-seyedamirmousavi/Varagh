package com.example.temporal.operations;

import com.example.temporal.models.Book;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.io.IOException;
import java.io.UncheckedIOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.LinkedHashMap;

public class BuildColophonOperation extends BaseOperation {
    public static final int VERSION = 2;
    public static final String STAGE = "BUILD_COLOPHON";
    public static final String PROMPT = """
            Generate colophon fields from verified metadata in the output language. Preserve the author, source attribution, and edition. Leave unverified fields empty.
            """;
    private static final String TRANSLATOR = "Astra 6.3";

    private final Book book;
    private final boolean original;

    private final int edition;
    private final Path destination;

    public BuildColophonOperation(Book book, String language, int edition, Path destination) {
        this(book,language,edition,destination,false);
    }

    public BuildColophonOperation(Book book, String language, int edition, Path destination, boolean original) {
        super(STAGE, original ? VERSION + 1 : VERSION, language);
        this.original = original;
        this.book = book;

        this.edition = edition;
        this.destination = destination;
    }

    @Override
    protected void execute() {
        if (book == null || language == null || language.isBlank() || edition < 0 || destination == null) {
            throw new IllegalStateException("Book metadata, language, edition and destination are required");
        }

        var fields = new LinkedHashMap<String, Object>();
        String title = book.titles() == null ? null : book.titles().get(language);
        if ((title == null || title.isBlank()) && book.languages() != null
                && !book.languages().isEmpty() && language.equals(book.languages().getFirst())) {
            title = book.title();
        }
        if (title != null && !title.isBlank()) fields.put("title", title);
        if (book.author() != null && !book.author().isBlank()) fields.put("author", book.author());
        fields.put("language", language);
        fields.put("edition", edition);
        if (!original) fields.put("translator", TRANSLATOR);
        if (book.gutenbergId() > 0) {
            fields.put("source", "https://www.gutenberg.org/ebooks/" + book.gutenbergId());
        }

        try {
            Path output = destination.toAbsolutePath();
            Files.createDirectories(output.getParent());
            new ObjectMapper().writerWithDefaultPrettyPrinter().writeValue(output.toFile(), fields);
        } catch (IOException error) {
            throw new UncheckedIOException("Could not write colophon", error);
        }
    }
}
