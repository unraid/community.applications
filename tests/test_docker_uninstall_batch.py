"""Exercise the complete uninstall entry point with a fake DockerClient."""
import json
import os
from pathlib import Path
import subprocess
import tempfile

SCRIPT = (Path(__file__).resolve().parents[1] / 'source/community.applications/usr/local/emhttp/plugins/community.applications/scripts/uninstallDocker.php')
CLIENT = '''<?php
class DockerClient {
    private $containers;
    function __construct() {
        $this->containers = array_map(fn($name) => ['Name'=>$name, 'Id'=>$name, 'ImageId'=>'shared', 'Running'=>true], ['one','two']);
    }
    function getDockerContainers() { return $this->containers; }
    function stopContainer($id) { return getenv('FAIL_STOP') === $id ? 'stop failed' : true; }
    function removeContainer($name, $id) {
        if (getenv('FAIL_REMOVE') === $id) return 'remove failed';
        $this->containers = array_filter($this->containers, fn($c) => $c['Id'] !== $id);
        return true;
    }
    function removeImage($id) {
        if ($this->containers) throw new Exception('attempted removal of shared image');
        return getenv('FAIL_IMAGE') ? 'image failed' : true;
    }
}
'''
with tempfile.TemporaryDirectory(prefix='ca-uninstall-test-') as directory:
    root = Path(directory)
    client = root / 'plugins/dynamix.docker.manager/include/DockerClient.php'
    client.parent.mkdir(parents=True)
    client.write_text(CLIENT)
    publish = root / 'webGui/include/publish.php'
    publish.parent.mkdir(parents=True)
    publish.write_text('<?php\nfunction publish($channel,$message,$len,$abort) { echo json_encode([$channel,$message])."\\n"; }\n')
    # Keep the production entry point intact, redirecting only its CA cache path.
    script = root / 'uninstallDocker.php'
    cache = root / 'info.json'
    script.write_text(SCRIPT.read_text().replace('/tmp/community.applications/tempFiles/info.json', str(cache)))
    runner = root / 'run.php'
    runner.write_text('<?php\n$docroot = '+json.dumps(str(root))+';\nrequire '+json.dumps(str(script))+';\n')

    def run(names, expected=0, **env):
        cache.write_text('cached')
        result = subprocess.run(['php', str(runner), *names, 'nchan'], text=True,
                                capture_output=True, env={**os.environ, **env})
        assert result.returncode == expected, (names, result.stdout, result.stderr)
        assert not result.stderr, result.stderr
        records = [json.loads(line) for line in result.stdout.splitlines() if line.startswith('[')]
        assert records and all(channel == 'docker' for channel, _ in records)
        messages = [message for _, message in records]
        assert messages[0] == "<p class='logLine'></p>"
        assert messages[-1] == '_DONE_' and messages.count('_DONE_') == 1
        return '\n'.join(messages)

    output = run(['one', 'two'])
    assert output.count('Successfully removed container:') == 2
    assert output.count('Successfully removed image:') == 1
    assert output.index('Successfully removed container: two') < output.index('Removing image:')
    assert not cache.exists()
    output = run(['one*two', 'one'])
    assert output.count('Successfully removed container:') == 2
    output = run(['one'])
    assert 'Keeping image' in output and 'Removing image:' not in output
    output = run(['missing', 'two'], 1)
    assert 'not installed' in output and 'Successfully removed container: two' in output
    output = run(['one', 'two'], 1, FAIL_STOP='one')
    assert 'Removing container: one' not in output and 'Successfully removed container: two' in output
    assert 'Keeping image' in output
    output = run(['one', 'two'], 1, FAIL_REMOVE='one')
    assert 'remove failed' in output and 'Successfully removed container: two' in output
    assert 'Keeping image' in output
    output = run(['one', 'two'], 1, FAIL_IMAGE='1')
    assert 'image failed' in output and 'finished with errors' in output
    for names in [[], ['--all'], ['bad name'], ['one**two']]:
        output = run(names, 1)
        assert 'Usage:' in output and 'Removing container:' not in output
        assert cache.exists()
print('Docker uninstall batch and failure tests passed')
