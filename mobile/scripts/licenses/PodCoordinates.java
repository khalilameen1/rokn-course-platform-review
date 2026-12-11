import java.nio.file.Files;
import java.nio.file.Path;
import java.util.TreeMap;
import org.ossreviewtoolkit.plugins.packagemanagers.cocoapods.LockfileKt;

class PodCoordinates {
    public static void main(String[] args) throws Exception {
        var lock = LockfileKt.parseLockfile(Files.readString(Path.of(args[0])));
        var versions = new TreeMap<String, String>();
        for (var pod : lock.getPods()) {
            var root = pod.getName().split("/", 2)[0];
            var version = pod.getVersion();
            var previous = versions.putIfAbsent(root, version);
            if (previous != null && !previous.equals(version)) {
                throw new IllegalArgumentException("Conflicting subspec versions for " + root);
            }
        }
        versions.forEach((name, version) -> System.out.println(name + "\t" + version));
    }
}
