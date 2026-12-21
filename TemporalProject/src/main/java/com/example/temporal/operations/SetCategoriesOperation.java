package com.example.temporal.operations;

public class SetCategoriesOperation extends BaseOperation {
    public static final int VERSION = 1;
    public static final String STAGE = "SET_CATEGORIES";
    public static final String PROMPT = """
            Choose the most relevant category IDs from the supplied catalog. Use only existing IDs and match the actual content, genre, and audience.
            """;

    private final ProductionContext context;

    public SetCategoriesOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            var catalog = context.categories();
            if (catalog == null || !catalog.isArray()) throw new IllegalStateException("Category catalog is unavailable");
            var allowed = new java.util.HashSet<String>();
            var options = new StringBuilder();
            for (var category : catalog) {
                String slug = category.path("slug").asText("");
                if (!slug.isBlank()) {
                    allowed.add(slug);
                    options.append(category).append('\n');
                }
            }
            var selected = context.askJson(PROMPT + " Return one to five existing slugs in the array categories.",
                    context.bookFacts() + "\nCategory catalog:\n" + options).path("categories");
            var slugs = new java.util.LinkedHashSet<String>();
            if (selected.isArray()) for (var item : selected) {
                if (allowed.contains(item.asText())) slugs.add(item.asText());
            }
            if (slugs.isEmpty() || slugs.size() > 5) throw new IllegalStateException("Model returned no valid category selection");
            context.metadata(this, java.util.Map.of("categories", slugs));
        });
    }
}
