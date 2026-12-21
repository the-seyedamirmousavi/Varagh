package com.example.temporal.operations;

import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import java.awt.image.BufferedImage;
import java.nio.file.*;
import java.util.List;
import javax.imageio.ImageIO;
import static org.junit.jupiter.api.Assertions.*;

class InstagramPostTest {
    @Test void finalJpegHasReadableWebsiteCode(@TempDir Path dir) throws Exception {
        var source=dir.resolve("art.png");
        ImageIO.write(new BufferedImage(1024,1536,BufferedImage.TYPE_INT_RGB),"png",source.toFile());
        var result=dir.resolve("post.jpg");
        BuildInstagramPostOperation.render(source,result,"مخلوق ویکتور | فرانکنشتاین",
                List.of("ویکتور از تکه‌های بدن مرده‌ها به اون جون داد.","سازنده‌اش از ترس فرار کرد و تنهاش گذاشت.","اون هم دنبال کسی گشت که ازش نترسه."));
        var img=ImageIO.read(result.toFile());
        assertEquals(1080,img.getWidth());
        assertEquals(1350,img.getHeight());
        assertTrue(Files.size(result)<1500*1024);
    }
}
