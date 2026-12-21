package com.example.temporal.services;

import com.sun.net.httpserver.HttpServer;
import org.junit.jupiter.api.*;
import org.springframework.web.client.RestClient;
import java.net.InetSocketAddress;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.CopyOnWriteArrayList;
import java.util.stream.IntStream;
import java.util.stream.Collectors;
import static org.junit.jupiter.api.Assertions.*;

class QueueControlTest {
    private final TaskQueue queue = new TaskQueue();
    private final CopyOnWriteArrayList<String> calls = new CopyOnWriteArrayList<>();
    private volatile String responseOverride;
    private HttpServer server;
    private TaskReceiver receiver;

    @BeforeEach void setup() throws Exception {
        server = HttpServer.create(new InetSocketAddress("127.0.0.1", 0), 0);
        server.createContext("/claim", exchange -> {
            calls.add(new String(exchange.getRequestBody().readAllBytes(), StandardCharsets.UTF_8));
            var generated = IntStream.range(0,4).mapToObj(i ->
                "{\"type\":\"AUTO_ART\",\"id\":\""+i+"\",\"book\":{\"title\":\"test\"},\"stages\":[\"BUILD_COVER\"]}")
                .collect(Collectors.joining(",", "{\"tasks\":[", "]}"));
            var tasks = (responseOverride == null ? generated : responseOverride).getBytes(StandardCharsets.UTF_8);
            exchange.getResponseHeaders().set("Content-Type","application/json");
            exchange.sendResponseHeaders(200, tasks.length);
            exchange.getResponseBody().write(tasks);
            exchange.close();
        });
        server.start();
        String url = "http://127.0.0.1:" + server.getAddress().getPort();
        receiver = new TaskReceiver(RestClient.builder(), queue, url+"/claim","test",10,url,false,false,false);
    }

    @AfterEach void close() { server.stop(0); }

    @Test void rejectsManualCommands() {
        assertThrows(IllegalStateException.class, () -> receiver.command("batch"));
        assertTrue(calls.isEmpty());
    }

    @Test void autoRequiresStartAndStopsWithoutDroppingReservations() {
        receiver.receiveTasks();
        assertTrue(calls.isEmpty());
        assertTrue(receiver.command("start").automatic());
        receiver.receiveTasks();
        assertEquals(1,calls.size());
        assertFalse(receiver.command("stop").automatic());
        queue.acknowledge(queue.poll());
        receiver.receiveTasks();
        assertEquals(3,queue.size());
        assertEquals(1,calls.size());
        receiver.command("start");
        assertEquals(2,calls.size());
        assertTrue(calls.getLast().contains("\"heldLeases\":[\""));
        assertTrue(calls.getFirst().contains("\"languagePreparation\":true"));
        assertTrue(calls.getFirst().contains("\"studioInstance\""));
        assertTrue(receiver.control().automatic());
    }
    @Test void focusStopsClaimsAndRestoresConfiguredCapacityAfterAcknowledgement() {
        responseOverride = """
                {"tasks":[
                  {"type":"AUTO_ART","id":"background","book":{"title":"Normal"},"stages":["BUILD_COVER"]},
                  {"type":"READER_PREPARATION","id":"customer","book":{"title":"Customer"},"stages":["TRANSLATE","PUBLISH"]}
                ]}
                """;
        var state = receiver.command("start");
        assertTrue(state.priorityFocus());
        assertEquals(1, state.capacity());
        assertEquals(2, state.held());
        var priority = queue.poll();
        assertEquals("customer", priority.id());
        receiver.receiveTasks();
        assertEquals(1, calls.size());
        assertNull(queue.poll());
        queue.acknowledge(priority);
        assertFalse(receiver.control().priorityFocus());
        assertEquals(4, receiver.control().capacity());
        responseOverride = "{\"tasks\":[]}";
        receiver.receiveTasks();
        assertEquals(2, calls.size());
        assertTrue(calls.getLast().contains("\"limit\":4"));
        assertEquals("background", queue.poll().id());
    }
}
