<?php
declare(strict_types=1);

/**
 * @author MGriesbach@gmail.com
 * @license http://www.opensource.org/licenses/mit-license.php The MIT License
 * @link http://github.com/MSeven/cakephp_queue
 */

namespace Queue\Test\TestCase\Model\Table;

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Driver\Postgres;
use Cake\Database\Driver\Sqlite;
use Cake\Database\Exception\QueryException;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventList;
use Cake\Event\EventManager;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Queue\Model\Entity\QueuedJob;
use Queue\Model\Enum\Priority;
use Queue\Model\Table\QueuedJobsTable;
use Queue\Queue\Task\ExampleTask;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use TestApp\Dto\MyTaskDto;
use Throwable;

/**
 * Queue\Model\Table\QueuedJobsTable Test Case
 */
class QueuedJobsTableTest extends TestCase {

	/**
	 * @var \Queue\Model\Table\QueuedJobsTable
	 */
	protected $QueuedJobs;

	/**
	 * @var array<string>
	 */
	protected array $fixtures = [
		'plugin.Queue.QueuedJobs',
		'plugin.Queue.QueueProcesses',
	];

	/**
	 * setUp method
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		$config = TableRegistry::getTableLocator()->exists('QueuedJobs') ? [] : ['className' => QueuedJobsTable::class];
		$this->QueuedJobs = $this->getTableLocator()->get('QueuedJobs', $config);
	}

	/**
	 * @return void
	 */
	public function tearDown(): void {
		parent::tearDown();

		Configure::delete('Queue.skipExistenceCheck');
		Configure::delete('Queue.skipLocked');
		(new ReflectionProperty(QueuedJobsTable::class, 'skipLockedSupport'))->setValue(null, []);
	}

	public function testSupportsSkipLocked(): void {
		Configure::write('Queue.skipLocked', true);
		$this->assertTrue($this->QueuedJobs->supportsSkipLocked());
		Configure::write('Queue.skipLocked', false);
		$this->assertFalse($this->QueuedJobs->supportsSkipLocked());
		Configure::delete('Queue.skipLocked');
		if ($this->QueuedJobs->getConnection()->getDriver() instanceof Sqlite) {
			$this->assertFalse($this->QueuedJobs->supportsSkipLocked());
		}
	}

	public function testLockClause(): void {
		foreach ([true => 'FOR UPDATE SKIP LOCKED', false => 'FOR UPDATE'] as $enabled => $expected) {
			Configure::write('Queue.skipLocked', (bool)$enabled);
			foreach (['Mysql', 'Postgres'] as $driver) {
				$this->assertSame($expected, (new ReflectionMethod(QueuedJobsTable::class, 'lockClause'))->invoke($this->QueuedJobs, $driver));
			}
		}
		$this->assertNull((new ReflectionMethod(QueuedJobsTable::class, 'lockClause'))->invoke($this->QueuedJobs, 'Sqlite'));
		$this->assertNull((new ReflectionMethod(QueuedJobsTable::class, 'lockClause'))->invoke($this->QueuedJobs, 'Sqlserver'));
	}

	/**
	 * @return array<string, array{0: \Throwable, 1: bool}>
	 */
	public static function transientLockErrorProvider(): array {
		$pdo = function (string $state, int $code): PDOException {
			$error = new PDOException('database error');
			$error->errorInfo = [$state, $code, 'database error'];

			return $error;
		};

		return [
			'mysql deadlock' => [$pdo('40001', 1213), true],
			'postgres deadlock' => [$pdo('40P01', 0), true],
			'mysql lock wait timeout' => [$pdo('HY000', 1205), true],
			'wrapped deadlock' => [new QueryException('SELECT 1', $pdo('40001', 1213)), true],
			'integrity violation' => [$pdo('23000', 1062), false],
			'not a database error' => [new RuntimeException('error'), false],
		];
	}

	/**
	 * @param \Throwable $error
	 * @param bool $expected
	 *
	 * @return void
	 */
	#[DataProvider('transientLockErrorProvider')]
	public function testIsTransientLockError(Throwable $error, bool $expected): void {
		$result = (new ReflectionMethod(QueuedJobsTable::class, 'isTransientLockError'))->invoke($this->QueuedJobs, $error);

		$this->assertSame($expected, $result);
	}

	public function testMarkJobDoneRetriesTransientError(): void {
		$job = $this->QueuedJobs->createJob('Foo', []);
		$error = new PDOException('deadlock');
		$error->errorInfo = ['40001', 1213, 'deadlock'];
		$queuedJobs = $this->getMockBuilder(QueuedJobsTable::class)
			->setConstructorArgs([['connection' => $this->QueuedJobs->getConnection(), 'table' => $this->QueuedJobs->getTable()]])
			->onlyMethods(['save', 'completionRetryBackoff'])
			->getMock();
		$queuedJobs->expects($this->exactly(2))->method('save')->willReturnCallback(function ($entity) use ($error) {
			static $attempt = 0;
			if (++$attempt === 1) {
				throw $error;
			}

			return $this->QueuedJobs->save($entity);
		});
		$queuedJobs->expects($this->once())->method('completionRetryBackoff');
		$this->assertTrue($queuedJobs->markJobDone($job));
		$this->assertNotNull($this->QueuedJobs->get($job->id)->completed);
	}

	/**
	 * @return array<string, array{0: class-string, 1: string, 2: bool, 3: bool}>
	 */
	public static function skipLockedDetectionProvider(): array {
		return [
			'mysql 8.0.0' => [Mysql::class, '8.0.0', false, false],
			'mysql 8.0.1' => [Mysql::class, '8.0.1', false, true],
			'mysql 5.7' => [Mysql::class, '5.7.44-log', false, false],
			'mariadb 10.5' => [Mysql::class, '10.5.25-MariaDB', true, false],
			'mariadb 10.6' => [Mysql::class, '10.6.12-MariaDB-1:10.6.12+maria~ubu2204', true, true],
			'mariadb 11.4' => [Mysql::class, '11.4.2-MariaDB', true, true],
			'postgres 9.4' => [Postgres::class, '9.4.26', false, false],
			'postgres 16' => [Postgres::class, '16.4 (Debian 16.4-1.pgdg120+2)', false, true],
			'unparsable' => [Mysql::class, 'unknown', false, false],
		];
	}

	/**
	 * @param class-string $driverClass
	 * @param string $version
	 * @param bool $mariadb
	 * @param bool $expected
	 *
	 * @return void
	 */
	#[DataProvider('skipLockedDetectionProvider')]
	public function testSupportsSkipLockedDetection(string $driverClass, string $version, bool $mariadb, bool $expected): void {
		$driver = $this->createStub($driverClass);
		$driver->method('version')->willReturn($version);
		if ($driver instanceof Mysql) {
			$driver->method('isMariadb')->willReturn($mariadb);
		}
		$connection = $this->createStub(Connection::class);
		$connection->method('getDriver')->willReturn($driver);
		$connection->method('configName')->willReturn('skip_locked_' . md5($driverClass . $version));
		$queuedJobs = $this->getMockBuilder(QueuedJobsTable::class)
			->disableOriginalConstructor()
			->onlyMethods(['getConnection'])
			->getMock();
		$queuedJobs->expects($this->once())->method('getConnection')->willReturn($connection);

		$this->assertSame($expected, $queuedJobs->supportsSkipLocked());
	}

	public function testMarkJobDoneRethrowsAfterLastAttempt(): void {
		$job = $this->QueuedJobs->createJob('Foo', []);
		$error = new PDOException('deadlock');
		$error->errorInfo = ['40001', 1213, 'deadlock'];
		$queuedJobs = $this->getMockBuilder(QueuedJobsTable::class)
			->setConstructorArgs([['connection' => $this->QueuedJobs->getConnection(), 'table' => $this->QueuedJobs->getTable()]])
			->onlyMethods(['save', 'completionRetryBackoff'])
			->getMock();
		$queuedJobs->expects($this->exactly(3))->method('save')->willThrowException($error);
		$queuedJobs->expects($this->exactly(2))->method('completionRetryBackoff');

		$this->expectExceptionObject($error);
		$queuedJobs->markJobDone($job);
	}

	public function testMarkJobDoneRethrowsNonTransientError(): void {
		$job = $this->QueuedJobs->createJob('Foo', []);
		$error = new RuntimeException('save failed');
		$queuedJobs = $this->getMockBuilder(QueuedJobsTable::class)
			->setConstructorArgs([['connection' => $this->QueuedJobs->getConnection(), 'table' => $this->QueuedJobs->getTable()]])
			->onlyMethods(['save'])
			->getMock();
		$queuedJobs->expects($this->once())->method('save')->willThrowException($error);
		$this->expectExceptionObject($error);
		$queuedJobs->markJobDone($job);
	}

	/**
	 * Basic Instance test
	 *
	 * @return void
	 */
	public function testQueueInstance() {
		$this->assertInstanceOf(QueuedJobsTable::class, $this->QueuedJobs);
	}

	/**
	 * Test the basic create and length evaluation functions.
	 *
	 * @return void
	 */
	public function testCreateAndCount() {
		// at first, the queue should contain 0 items.
		$this->assertSame(0, $this->QueuedJobs->getLength());

		// create a job
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', [
			'some' => 'random',
			'test' => 'data',
		]));

		// test if queue Length is 1 now.
		$this->assertSame(1, $this->QueuedJobs->getLength());

		//create some more jobs
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.Example', [
			'some' => 'random',
			'test' => 'data2',
		]));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.Example', [
			'some' => 'random',
			'test' => 'data3',
		]));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.ExceptionExample', [
			'some' => 'random',
			'test' => 'data4',
		]));

		//overall queueLength should now be 4
		$this->assertSame(4, $this->QueuedJobs->getLength());

		// there should be 1 task of type 'Foo', one of type 'Queue.ExceptionExample' and 2 of type 'Queue.Example'
		$this->assertSame(1, $this->QueuedJobs->getLength('Foo'));
		$this->assertSame(2, $this->QueuedJobs->getLength('Queue.Example'));
		$this->assertSame(1, $this->QueuedJobs->getLength('Queue.ExceptionExample'));
	}

	/**
	 * @return void
	 */
	public function testMarkJobDone() {
		$job = $this->QueuedJobs->createJob('Foo', [
			'some' => 'random',
			'test' => 'data',
		]);
		$this->assertTrue($this->QueuedJobs->markJobDone($job));
	}

	/**
	 * @return void
	 */
	public function testMarkJobFailed() {
		$job = $this->QueuedJobs->createJob('Foo', [
			'some' => 'random',
			'test' => 'data',
		]);
		$this->assertTrue($this->QueuedJobs->markJobFailed($job));
	}

	/**
	 * A failure message larger than the TEXT column must be truncated instead of
	 * overflowing the column and throwing while recording the failure.
	 *
	 * @return void
	 */
	public function testMarkJobFailedTruncatesOversizedMessage() {
		$job = $this->QueuedJobs->createJob('Foo', ['test' => 'data']);
		$oversized = str_repeat('x', QueuedJobsTable::FAILURE_MESSAGE_MAX_LENGTH + 5000);

		$this->assertTrue($this->QueuedJobs->markJobFailed($job, $oversized));

		$stored = $this->QueuedJobs->get($job->id);
		$this->assertNotNull($stored->failure_message);
		$this->assertLessThanOrEqual(QueuedJobsTable::FAILURE_MESSAGE_MAX_LENGTH, strlen((string)$stored->failure_message));
	}

	/**
	 * @return void
	 */
	public function testFlushFailedJobs() {
		$this->QueuedJobs->createJob('Foo', [
			'some' => 'random',
			'test' => 'data',
		]);
		$this->assertSame(0, $this->QueuedJobs->flushFailedJobs());
	}

	/**
	 * requestJob() must not use double-quoted string literals: with ANSI_QUOTES in the sql_mode
	 * (e.g. the default on DigitalOcean managed MySQL) MySQL reads "..." as an identifier,
	 * so the job query failed with "Unknown column '<now>' in 'field list'".
	 *
	 * @return void
	 */
	public function testRequestJobWithAnsiQuotes() {
		$connection = $this->QueuedJobs->getConnection();
		if (!$connection->getDriver() instanceof Mysql) {
			$this->markTestSkipped('ANSI_QUOTES is a MySQL sql_mode.');
		}

		$sqlMode = $connection->execute('SELECT @@SESSION.sql_mode')->fetchColumn(0);
		$connection->execute("SET SESSION sql_mode = CONCAT_WS(',', @@SESSION.sql_mode, 'ANSI_QUOTES')");
		try {
			$this->QueuedJobs->createJob('Foo', ['some' => 'data']);
			$capabilities = [
				'Foo' => [
					'name' => 'Foo',
					'timeout' => 100,
					'retries' => 2,
					'rate' => 1,
					'costs' => 0,
					'unique' => false,
				],
			];

			$job = $this->QueuedJobs->requestJob($capabilities);

			$this->assertNotNull($job);
			$this->assertSame('Foo', $job->job_task);
		} finally {
			$connection->execute('SET SESSION sql_mode = ' . $connection->getDriver()->quote((string)$sqlMode));
		}
	}

	/**
	 * Test the basic create and fetch functions.
	 *
	 * @return void
	 */
	public function testCreateAndFetch() {
		//$capabilities is a list of tasks the worker can run.
		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 100,
				'retries' => 2,
				'rate' => 0,
				'costs' => 0,
				'unique' => false,
			],
		];
		$testData = [
			'x1' => 'y1',
			'x2' => 'y2',
			'x3' => 'y3',
			'x4' => 'y4',
		];

		// start off empty.
		$this->assertSame([], $this->QueuedJobs->find()->toArray());
		// at first, the queue should contain 0 items.
		$this->assertSame(0, $this->QueuedJobs->getLength());
		// there are no jobs, so we cant fetch any.
		$this->assertNull($this->QueuedJobs->requestJob($capabilities));
		// insert one job.
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $testData));

		// fetch and check the first job.
		$job = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame(1, $job->id);
		$this->assertSame('Foo', $job->job_task);
		$this->assertSame(1, $job->attempts);
		$this->assertNull($job->completed);
		$this->assertSame($testData, $job->data);

		// after this job has been fetched, it may not be reassigned.
		$result = $this->QueuedJobs->requestJob($capabilities);
		$this->assertNull($result);

		// queue length is still 1 since the first job did not finish.
		$this->assertSame(1, $this->QueuedJobs->getLength());

		// Now mark Foo as done
		$this->assertTrue($this->QueuedJobs->markJobDone($job));

		// Should be 0 again.
		$this->assertSame(0, $this->QueuedJobs->getLength());
	}

	/**
	 * Tests that FQCN for job task resolves to job name.
	 *
	 * @return void
	 */
	public function testCreateWithFqcn() {
		$queuedJob = $this->QueuedJobs->createJob(ExampleTask::class, [
			'some' => 'random',
			'test' => 'data',
		]);
		$this->assertTrue((bool)$queuedJob);
		$this->assertSame(ExampleTask::taskName(), $queuedJob->job_task);
	}

	/**
	 * Tests that string for job task, with "skipExistenceCheck" set to true, results in a successfully created job.
	 *
	 * @return void
	 */
	public function testCreateWithSkipExistenceCheck() {
		Configure::write('Queue.skipExistenceCheck', true);

		$queuedJob = $this->QueuedJobs->createJob('FooDoesNotExist', [
			'some' => 'random',
			'test' => 'data',
		]);
		$this->assertTrue((bool)$queuedJob);
	}

	/**
	 * @return void
	 */
	public function testCreateWithDto() {
		$array = [
			'some' => 'random',
			'test' => 'data',
		];
		$dto = new MyTaskDto($array);

		$queuedJob = $this->QueuedJobs->createJob(ExampleTask::class, $dto);
		$this->assertTrue((bool)$queuedJob);
		$this->assertSame($array, $queuedJob->data);
	}

	/**
	 * @return void
	 */
	public function testCreateWithObject() {
		$array = [
			'some' => 'random',
			'test' => 'data',
		];
		$dto = new class () {
			/**
			 * @return string[]
			 */
			public function toArray(): array {
				return [
					'some' => 'random',
					'test' => 'data',
				];
			}
		};

		$queuedJob = $this->QueuedJobs->createJob(ExampleTask::class, $dto);
		$this->assertTrue((bool)$queuedJob);
		$this->assertSame($array, $queuedJob->data);
	}

	/**
	 * Test the delivery of jobs in sequence, skipping fetched but not completed tasks.
	 *
	 * @return void
	 */
	public function testSequence() {
		//$capabilities is a list of tasks the worker can run.
		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 100,
				'retries' => 2,
				'rate' => 0,
				'costs' => 0,
				'unique' => false,
			],
		];
		// at first, the queue should contain 0 items.
		$this->assertSame(0, $this->QueuedJobs->getLength());
		// create some more jobs
		foreach (range(0, 9) as $num) {
			$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', [
				'tasknum' => $num,
			]));
		}
		// 10 jobs in the queue.
		$this->assertSame(10, $this->QueuedJobs->getLength());

		// jobs should be fetched in the original sequence.
		$array = [];
		foreach (range(0, 4) as $num) {
			$this->QueuedJobs->clearKey();
			$array[$num] = $this->QueuedJobs->requestJob($capabilities);
			$jobData = $array[$num]['data'];
			$this->assertSame($num, $jobData['tasknum']);
		}
		// now mark them as done
		foreach (range(0, 4) as $num) {
			$this->assertTrue($this->QueuedJobs->markJobDone($array[$num]));
			$this->assertSame(9 - $num, $this->QueuedJobs->getLength());
		}

		// jobs should be fetched in the original sequence.
		foreach (range(5, 9) as $num) {
			$job = $this->QueuedJobs->requestJob($capabilities);
			$jobData = $job->data;
			$this->assertSame($num, $jobData['tasknum']);
			$this->assertTrue($this->QueuedJobs->markJobDone($job));
			$this->assertSame(9 - $num, $this->QueuedJobs->getLength());
		}
	}

	/**
	 * Test creating Jobs to run close to a specified time, and strtotime parsing.
	 * Using toUnixString() function to convert Time object to timestamp, instead of strtotime
	 *
	 * @return void
	 */
	public function testNotBefore() {
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', null, ['notBefore' => '+ 1 Min']));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', null, ['notBefore' => '+ 1 Day']));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', null, ['notBefore' => '2009-07-01 12:00:00']));
		$data = $this->QueuedJobs->find('all')->toArray();
		$this->assertWithinRange((new DateTime('+ 1 Min'))->toUnixString(), $data[0]['notbefore']->toUnixString(), 60);
		$this->assertWithinRange((new DateTime('+ 1 Day'))->toUnixString(), $data[1]['notbefore']->toUnixString(), 60);
		$this->assertWithinRange((new DateTime('2009-07-01 12:00:00'))->toUnixString(), $data[2]['notbefore']->toUnixString(), 60);
	}

	/**
	 * Test Job reordering depending on 'notBefore' field.
	 * Jobs with an expired notbefore field should be executed before any other job without specific timing info.
	 *
	 * @return void
	 */
	public function testNotBeforeOrder() {
		$this->_needsConnection();

		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 100,
				'retries' => 2,
				'rate' => 0,
				'costs' => 0,
				'unique' => false,
			],
			'Queue.Example' => [
				'name' => 'Queue.Example',
				'timeout' => 100,
				'retries' => 2,
				'rate' => 0,
				'costs' => 0,
				'unique' => false,
			],
		];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.Example'));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.Example'));
		// create a task with it's execution target some seconds in the past, so it should jump to the top of the list.
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', ['three'], ['notBefore' => '- 3 Seconds']));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', ['two'], ['notBefore' => '- 5 Seconds']));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', ['one'], ['notBefore' => '- 7 Seconds']));

		// when using requestJob, the jobs we just created should be delivered in this order, NOT the order in which they where created.
		$expected = [
			[
				'name' => 'Foo',
				'data' => ['one'],
			],
			[
				'name' => 'Foo',
				'data' => ['two'],
			],
			[
				'name' => 'Foo',
				'data' => ['three'],
			],
			[
				'name' => 'Queue.Example',
				'data' => null,
			],
			[
				'name' => 'Queue.Example',
				'data' => null,
			],
		];

		foreach ($expected as $item) {
			$this->QueuedJobs->clearKey();
			$tmp = $this->QueuedJobs->requestJob($capabilities);

			$this->assertSame($item['name'], $tmp['job_task']);
			$dataValue = $tmp['data'];
			$this->assertEquals($item['data'], $dataValue);
		}
	}

	/**
	 * @return void
	 */
	public function testFindQueued() {
		$queued = $this->QueuedJobs->find('queued')->count();
		$this->assertSame(0, $queued);
	}

	/**
	 * Job Rate limiting.
	 * Do not execute jobs of a certain type more often than once every X seconds.
	 *
	 * @return void
	 */
	public function testRateLimit() {
		$this->_needsConnection();

		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 101,
				'retries' => 2,
				'rate' => 2,
				'costs' => 0,
				'unique' => false,
			],
			'Queue.Example' => [
				'name' => 'Queue.Example',
				'timeout' => 101,
				'retries' => 2,
				'costs' => 0,
				'unique' => false,
			],
		];

		// clear out the rate history
		$this->QueuedJobs->rateHistory = [];

		$data1 = ['key' => 1];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data1));
		$data2 = ['key' => 2];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data2));
		$data3 = ['key' => 3];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data3));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.Example'));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.Example'));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.Example'));
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Queue.Example'));

		//At first we get Foo-1.
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame($data1, $tmp['data']);

		//The rate limit should now skip over Foo-2 and fetch a Queue.Example.
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Queue.Example', $tmp['job_task']);
		$this->assertNull($tmp['data']);

		usleep(100000);
		//and again.
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Queue.Example', $tmp['job_task']);
		$this->assertNull($tmp['data']);

		//Then some time passes
		sleep(2);

		//Now we should get Foo-2
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame($data2, $tmp['data']);

		//and again rate limit to Queue.Example.
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Queue.Example', $tmp['job_task']);
		$this->assertNull($tmp['data']);

		//Then some more time passes
		sleep(2);

		//Now we should get Foo-3
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame($data3, $tmp['data']);

		//and again rate limit to Queue.Example.
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Queue.Example', $tmp['job_task']);
		$this->assertNull($tmp['data']);

		//and now the queue is empty
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertNull($tmp);
	}

	/**
	 * Are those tests still valid? //FIXME
	 *
	 * @return void
	 */
	public function _testRequeueAfterTimeout() {
		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 1,
				'retries' => 2,
				'rate' => 0,
				'costs' => 0,
				'unique' => false,
			],
		];

		$data = [
			'key' => '1',
		];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data));

		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame($data, $tmp['data']);
		$this->assertSame(0, $tmp['attempts']);
		sleep(2);

		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame($data, $tmp['data']);
		$this->assertSame(1, $tmp['attempts']);
		$this->assertSame('Restart after timeout', $tmp['failure_message']);
	}

	/**
	 * Tests whether the timeout of second tasks doesn't interfere with
	 * requeue of tasks
	 *
	 * Are those tests still valid? //FIXME
	 *
	 * @return void
	 */
	public function _testRequeueAfterTimeout2() {
		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 1,
				'retries' => 2,
				'rate' => 0,
			],
			'task2' => [
				'name' => 'task2',
				'timeout' => 100,
				'retries' => 2,
				'rate' => 0,
			],
		];

		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', ['1']));

		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame(['1'], $tmp['data']);
		$this->assertSame('0', $tmp['attempts']);
		sleep(2);

		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame(['1'], $tmp['data']);
		$this->assertSame('1', $tmp['attempts']);
		$this->assertSame('Restart after timeout', $tmp['failure_message']);
	}

	/**
	 * @return void
	 */
	public function testRequestJob() {
		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 1,
				'retries' => 2,
				'rate' => 0,
				'costs' => 0,
				'unique' => false,
			],
		];

		$queuedJob = $this->QueuedJobs->requestJob($capabilities);
		$this->assertNull($queuedJob);
	}

	/**
	 * Testing request grouping.
	 *
	 * @return void
	 */
	public function testRequestGroup() {
		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 1,
				'retries' => 2,
				'rate' => 0,
				'costs' => 0,
				'unique' => false,
			],
		];

		// create an ungrouped task
		$data = ['key' => 1];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data));
		//create a Grouped Task
		$data2 = ['key' => 2];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data2, ['group' => 'testgroup']));

		// Fetching without group should completely ignore the Group field.
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame($data, $tmp['data']);

		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$this->assertSame('Foo', $tmp['job_task']);

		$this->assertSame($data2, $tmp['data']);

		// well, lets try that Again, while limiting by Group
		// create an ungrouped task
		$data3 = ['key' => 3];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data3));
		//create a Grouped Task
		$data4 = ['key' => 4];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data4, ['group' => 'testgroup', 'reference' => 'Job number 4']));
		$data5 = ['key' => 5];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data5, ['reference' => 'Job number 5']));
		$data6 = ['key' => 6];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data6, ['group' => 'testgroup', 'reference' => 'Job number 6']));

		// we should only get tasks 4 and 6, in that order, when requesting inside the group
		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities, ['testgroup']);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame($data4, $tmp['data']);

		$this->QueuedJobs->clearKey();
		$tmp = $this->QueuedJobs->requestJob($capabilities, ['testgroup', '-excluded']);
		$this->assertSame('Foo', $tmp['job_task']);
		$this->assertSame($data6, $tmp['data']);

		// use FindProgress on the testgroup:
		$progress = $this->QueuedJobs->find(
			'all',
			conditions: [
				'job_group' => 'testgroup',
			],
		)->toArray();

		$this->assertSame(3, count($progress));

		$this->assertNull($progress[0]['reference']);
		$this->assertSame('Job number 4', $progress[1]['reference']);
		$this->assertSame('Job number 6', $progress[2]['reference']);
	}

	/**
	 * @return void
	 */
	public function testPriority() {
		$capabilities = [
			'Foo' => [
				'name' => 'Foo',
				'timeout' => 1,
				'retries' => 2,
				'rate' => 0,
				'costs' => 0,
				'unique' => false,
			],
		];

		$data = ['key' => 'k1'];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data));

		$data = ['key' => 'k2'];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data, ['priority' => Priority::Critical]));

		$data = ['key' => 'k3'];
		$this->assertTrue((bool)$this->QueuedJobs->createJob('Foo', $data, ['priority' => 6]));

		$tmp = $this->QueuedJobs->requestJob($capabilities);
		$data = $tmp->data;
		$this->assertSame(['key' => 'k2'], $data);
	}

	/**
	 * @return void
	 */
	public function testCreateJobUniqueReturnsExistingPendingJob(): void {
		$first = $this->QueuedJobs->createJob(
			'Foo',
			['k' => 'v1'],
			['reference' => 'tenant-1', 'unique' => true],
		);

		$second = $this->QueuedJobs->createJob(
			'Foo',
			['k' => 'v2'],
			['reference' => 'tenant-1', 'unique' => true],
		);

		$this->assertSame($first->id, $second->id, 'unique should return the existing pending job');
		// Original payload is preserved; the second call is a no-op insert.
		$this->assertSame(['k' => 'v1'], $second->data);
		$this->assertSame(1, $this->QueuedJobs->find()->where(['reference' => 'tenant-1'])->count());
	}

	/**
	 * Once the first job is completed, a later `unique` call must create a
	 * fresh row -- otherwise the next scheduled run could never enqueue.
	 *
	 * @return void
	 */
	public function testCreateJobUniqueInsertsAgainAfterCompletion(): void {
		$first = $this->QueuedJobs->createJob(
			'Foo',
			null,
			['reference' => 'tenant-2', 'unique' => true],
		);

		$first->completed = new DateTime();
		$this->QueuedJobs->saveOrFail($first);

		$second = $this->QueuedJobs->createJob(
			'Foo',
			null,
			['reference' => 'tenant-2', 'unique' => true],
		);

		$this->assertNotSame($first->id, $second->id);
		$this->assertSame(2, $this->QueuedJobs->find()->where(['reference' => 'tenant-2'])->count());
	}

	/**
	 * Dedup is scoped to (reference, job_task) -- a different task name with
	 * the same reference still inserts.
	 *
	 * @return void
	 */
	public function testCreateJobUniqueIsScopedByJobTask(): void {
		Configure::write('Queue.skipExistenceCheck', true);

		$foo = $this->QueuedJobs->createJob(
			'Foo',
			null,
			['reference' => 'shared-ref', 'unique' => true],
		);

		$bar = $this->QueuedJobs->createJob(
			'Bar',
			null,
			['reference' => 'shared-ref', 'unique' => true],
		);

		$this->assertNotSame($foo->id, $bar->id);
		$this->assertSame('Foo', $foo->job_task);
		$this->assertSame('Bar', $bar->job_task);
	}

	/**
	 * Without `unique`, two calls with the same reference both insert -- BC
	 * preserved for callers that use `reference` for audit but want every
	 * scheduled run to enqueue independently.
	 *
	 * @return void
	 */
	public function testCreateJobWithoutUniqueDoesNotDedupe(): void {
		$first = $this->QueuedJobs->createJob('Foo', null, ['reference' => 'tenant-3']);
		$second = $this->QueuedJobs->createJob('Foo', null, ['reference' => 'tenant-3']);

		$this->assertNotSame($first->id, $second->id);
		$this->assertSame(2, $this->QueuedJobs->find()->where(['reference' => 'tenant-3'])->count());
	}

	/**
	 * `unique` without a `reference` is a programming error -- fail fast at
	 * the call site rather than silently inserting an undeduped row.
	 *
	 * @return void
	 */
	public function testCreateJobUniqueWithoutReferenceThrows(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/unique.*reference/i');

		$this->QueuedJobs->createJob('Foo', null, ['unique' => true]);
	}

	/**
	 * @return void
	 */
	public function testIsQueued() {
		$result = $this->QueuedJobs->isQueued('foo-bar');
		$this->assertFalse($result);

		$queuedJob = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'foo-bar',
		]);
		$this->QueuedJobs->saveOrFail($queuedJob);

		$result = $this->QueuedJobs->isQueued('foo-bar');
		$this->assertTrue($result);

		$queuedJob->completed = new DateTime();
		$this->QueuedJobs->saveOrFail($queuedJob);

		$result = $this->QueuedJobs->isQueued('foo-bar');
		$this->assertFalse($result);
	}

	/**
	 * A job that has exhausted its retries (status = aborted) is terminal and
	 * must no longer count as queued, even though it has no completed stamp.
	 * Normal null-status rows still count.
	 *
	 * @return void
	 */
	public function testIsQueuedExcludesAborted() {
		$queuedJob = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'foo-bar',
		]);
		$this->QueuedJobs->saveOrFail($queuedJob);
		$this->assertTrue($this->QueuedJobs->isQueued('foo-bar'));

		$this->QueuedJobs->markJobAborted($queuedJob);
		$this->assertFalse($this->QueuedJobs->isQueued('foo-bar'));
	}

	/**
	 * markJobAborted() stamps the terminal status without touching completed.
	 *
	 * @return void
	 */
	public function testMarkJobAborted() {
		$queuedJob = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'foo-bar',
		]);
		$this->QueuedJobs->saveOrFail($queuedJob);

		$this->assertTrue($this->QueuedJobs->markJobAborted($queuedJob));

		$reloaded = $this->QueuedJobs->get($queuedJob->id);
		$this->assertSame(QueuedJobsTable::STATUS_ABORTED, $reloaded->status);
		$this->assertNull($reloaded->completed);
	}

	/**
	 * Aborted jobs keep `completed IS NULL` but are terminal, so they must not
	 * be counted by the pending stats/count used on the admin dashboard.
	 *
	 * @return void
	 */
	public function testGetPendingCountExcludesAborted() {
		$pending = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'pending-one',
		]);
		$this->QueuedJobs->saveOrFail($pending);

		$aborted = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'aborted-one',
		]);
		$this->QueuedJobs->saveOrFail($aborted);
		$this->QueuedJobs->markJobAborted($aborted);

		$this->assertSame(1, $this->QueuedJobs->getPendingCount());

		$statsRefs = $this->QueuedJobs->getPendingStats()->all()->extract('reference')->toArray();
		$this->assertContains('pending-one', $statsRefs);
		$this->assertNotContains('aborted-one', $statsRefs);
	}

	/**
	 * @return void
	 */
	public function testCreateJobUniqueIgnoresAborted() {
		$first = $this->QueuedJobs->createJob('Queue.Example', null, ['reference' => 'ref-1', 'unique' => true]);
		$this->QueuedJobs->markJobAborted($first);

		$second = $this->QueuedJobs->createJob('Queue.Example', null, ['reference' => 'ref-1', 'unique' => true]);

		$this->assertNotSame($first->id, $second->id);
	}

	/**
	 * Attempts are counted on fetch, so a running job must not count as failed.
	 *
	 * @return void
	 */
	public function testResetSkipsRunningJobs() {
		$running = $this->QueuedJobs->newEntity(['job_task' => 'Foo', 'attempts' => 1, 'fetched' => new DateTime(), 'workerkey' => 'abc']);
		$this->QueuedJobs->saveOrFail($running);
		$failed = $this->QueuedJobs->newEntity(['job_task' => 'Foo', 'attempts' => 1, 'fetched' => new DateTime(), 'failure_message' => 'Boom']);
		$this->QueuedJobs->saveOrFail($failed);
		$aborted = $this->QueuedJobs->newEntity(['job_task' => 'Foo', 'attempts' => 2, 'fetched' => new DateTime(), 'status' => QueuedJobsTable::STATUS_ABORTED]);
		$this->QueuedJobs->saveOrFail($aborted);

		$this->assertSame(2, $this->QueuedJobs->reset());

		$this->assertSame('abc', $this->QueuedJobs->get($running->id)->workerkey);
		$this->assertSame(0, $this->QueuedJobs->get($failed->id)->attempts);
		$this->assertNull($this->QueuedJobs->get($aborted->id)->status);
	}

	/**
	 * @return void
	 */
	public function testAbortStaleJobs() {
		$tasks = ['Foo' => ['timeout' => 60, 'retries' => 1]];
		$stale = $this->QueuedJobs->newEntity(['job_task' => 'Foo', 'attempts' => 2, 'fetched' => (new DateTime())->subMinutes(5)]);
		$this->QueuedJobs->saveOrFail($stale);
		$retryLeft = $this->QueuedJobs->newEntity(['job_task' => 'Foo', 'attempts' => 1, 'fetched' => (new DateTime())->subMinutes(5)]);
		$this->QueuedJobs->saveOrFail($retryLeft);
		$stillRunning = $this->QueuedJobs->newEntity(['job_task' => 'Foo', 'attempts' => 2, 'fetched' => new DateTime()]);
		$this->QueuedJobs->saveOrFail($stillRunning);

		$this->assertSame(1, $this->QueuedJobs->abortStaleJobs($tasks));

		$this->assertSame(QueuedJobsTable::STATUS_ABORTED, $this->QueuedJobs->get($stale->id)->status);
		$this->assertNull($this->QueuedJobs->get($retryLeft->id)->status);
		$this->assertNull($this->QueuedJobs->get($stillRunning->id)->status);
	}

	/**
	 * @return void
	 */
	public function testMarkJobDoneClearsAbortedAndFailure() {
		$job = $this->QueuedJobs->createJob('Queue.Example');
		$this->QueuedJobs->markJobFailed($job, 'Worker process terminated by signal');
		$this->QueuedJobs->markJobAborted($job);

		$this->QueuedJobs->markJobDone($job);

		$job = $this->QueuedJobs->get($job->id);
		$this->assertNotNull($job->completed);
		$this->assertNull($job->status);
		$this->assertNull($job->failure_message);
	}

	/**
	 * @return void
	 */
	public function testCloneAndRerunClearAbortedStatus() {
		$job = $this->QueuedJobs->createJob('Queue.Example');
		$this->QueuedJobs->markJobAborted($job);
		$job = $this->QueuedJobs->get($job->id);

		$clone = $this->QueuedJobs->clone($job);
		$this->assertNull($clone->status);

		$this->QueuedJobs->updateAll(['completed' => new DateTime(), 'status' => QueuedJobsTable::STATUS_ABORTED], ['id' => $job->id]);
		$this->QueuedJobs->rerun($job->id);
		$this->assertNull($this->QueuedJobs->get($job->id)->status);
	}

	/**
	 * @return void
	 */
	public function testCleanOldJobsAbortedRetention() {
		$old = $this->QueuedJobs->newEntity(['job_task' => 'Foo', 'attempts' => 2, 'fetched' => (new DateTime())->subDays(10), 'status' => QueuedJobsTable::STATUS_ABORTED]);
		$this->QueuedJobs->saveOrFail($old);
		$recent = $this->QueuedJobs->newEntity(['job_task' => 'Foo', 'attempts' => 2, 'fetched' => (new DateTime())->subDays(1), 'status' => QueuedJobsTable::STATUS_ABORTED]);
		$this->QueuedJobs->saveOrFail($recent);

		$this->QueuedJobs->cleanOldJobs();
		$this->assertTrue($this->QueuedJobs->exists(['id' => $old->id]), 'Aborted jobs are kept by default');

		Configure::write('Queue.cleanupAbortedTimeout', 7 * QueuedJobsTable::DAY);
		$this->QueuedJobs->cleanOldJobs();
		Configure::delete('Queue.cleanupAbortedTimeout');

		$this->assertFalse($this->QueuedJobs->exists(['id' => $old->id]));
		$this->assertTrue($this->QueuedJobs->exists(['id' => $recent->id]));
	}

	/**
	 * @return void
	 */
	public function testResetAborted() {
		$aborted = $this->QueuedJobs->createJob('Queue.Example');
		$this->QueuedJobs->markJobAborted($aborted);
		$pending = $this->QueuedJobs->createJob('Queue.Example');

		$this->assertSame(1, $this->QueuedJobs->resetAborted());
		$this->assertSame(0, $this->QueuedJobs->getAbortedCount());
		$this->assertSame(2, $this->QueuedJobs->getPendingCount());
		$this->assertNotNull($pending->id);
	}

	/**
	 * @return void
	 */
	public function testGetAbortedStats() {
		$pending = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'pending-one',
		]);
		$this->QueuedJobs->saveOrFail($pending);

		foreach (['aborted-one', 'aborted-two'] as $reference) {
			$aborted = $this->QueuedJobs->newEntity([
				'key' => 'key',
				'job_task' => 'FooBar',
				'reference' => $reference,
			]);
			$this->QueuedJobs->saveOrFail($aborted);
			$this->QueuedJobs->markJobAborted($aborted);
		}

		$completed = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'completed-one',
			'status' => QueuedJobsTable::STATUS_ABORTED,
			'completed' => new DateTime(),
		]);
		$this->QueuedJobs->saveOrFail($completed);

		$this->assertSame(2, $this->QueuedJobs->getAbortedCount());

		$refs = $this->QueuedJobs->getAbortedStats()->all()->extract('reference')->toArray();
		$this->assertSame(['aborted-two', 'aborted-one'], $refs);
	}

	/**
	 * @return void
	 */
	public function testGetAbortedStatsAfterReset() {
		$aborted = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'attempts' => 1,
		]);
		$this->QueuedJobs->saveOrFail($aborted);
		$this->QueuedJobs->markJobAborted($aborted);
		$this->assertSame(1, $this->QueuedJobs->getAbortedCount());

		$this->QueuedJobs->reset($aborted->id);

		$this->assertSame(0, $this->QueuedJobs->getAbortedCount());
		$this->assertSame(1, $this->QueuedJobs->getPendingCount());
	}

	/**
	 * getLength() backs the dashboard "Pending Jobs (new/current)" card; it must
	 * exclude aborted jobs so the card total stays consistent with the pending
	 * list (getPendingStats()), which already excludes them.
	 *
	 * @return void
	 */
	public function testGetLengthExcludesAborted() {
		$job = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'len-one',
		]);
		$this->QueuedJobs->saveOrFail($job);
		$this->assertSame(1, $this->QueuedJobs->getLength());

		$this->QueuedJobs->markJobAborted($job);
		$this->assertSame(0, $this->QueuedJobs->getLength());
	}

	/**
	 * Resetting an aborted job for rerun must clear its terminal status so it
	 * counts as pending again and gets picked up.
	 *
	 * @return void
	 */
	public function testResetClearsAbortedStatus() {
		$job = $this->QueuedJobs->newEntity([
			'key' => 'key',
			'job_task' => 'FooBar',
			'reference' => 'reset-me',
			'attempts' => 3,
		]);
		$this->QueuedJobs->saveOrFail($job);
		$this->QueuedJobs->markJobAborted($job);
		$this->assertSame(0, $this->QueuedJobs->getPendingCount());

		$this->QueuedJobs->reset($job->id, true);

		$reloaded = $this->QueuedJobs->get($job->id);
		$this->assertNull($reloaded->status);
		$this->assertSame(1, $this->QueuedJobs->getPendingCount());
	}

	/**
	 * @return void
	 */
	public function testGetStats() {
		$queuedJob = $this->QueuedJobs->newEntity([
			'job_task' => 'Foo',
			'completed' => (new DateTime())->subHours(2),
			'fetched' => (new DateTime())->subHours(3),
			'created' => (new DateTime())->subHours(5),
		]);
		$this->QueuedJobs->saveOrFail($queuedJob);

		$stats = $this->QueuedJobs->getStats();
		$this->assertCount(1, $stats);

		$queuedJob = array_shift($stats);
		$this->assertSame(1, $queuedJob->num);
		$this->assertWithinRange(10800, (int)$queuedJob->alltime, 1);

		$this->assertWithinRange(3600, (int)$queuedJob->runtime, 1);
		$this->assertWithinRange(7200, (int)$queuedJob->fetchdelay, 1);
	}

	/**
	 * @return void
	 */
	public function testGetHeatmapData(): void {
		// Create jobs with different timestamps
		$now = new DateTime();

		$queuedJob = $this->QueuedJobs->newEntity([
			'job_task' => 'Foo',
			'created' => $now->subHours(2),
			'completed' => $now->subHours(1),
		]);
		$this->QueuedJobs->saveOrFail($queuedJob);

		$queuedJob2 = $this->QueuedJobs->newEntity([
			'job_task' => 'Foo',
			'created' => $now->subHours(3),
			'completed' => $now->subHours(2),
		]);
		$this->QueuedJobs->saveOrFail($queuedJob2);

		$result = $this->QueuedJobs->getHeatmapData('created', 30);

		// Check grid structure is 7x24
		$this->assertArrayHasKey('grid', $result);
		$this->assertArrayHasKey('summary', $result);
		$this->assertCount(7, $result['grid']);
		foreach ($result['grid'] as $hours) {
			$this->assertCount(24, $hours);
		}

		// Check summary fields
		$this->assertArrayHasKey('total', $result['summary']);
		$this->assertArrayHasKey('avgPerHour', $result['summary']);
		$this->assertArrayHasKey('peakHour', $result['summary']);
		$this->assertArrayHasKey('peakCount', $result['summary']);
		$this->assertArrayHasKey('quietestHour', $result['summary']);
		$this->assertArrayHasKey('quietestCount', $result['summary']);
		$this->assertArrayHasKey('busiestDay', $result['summary']);
		$this->assertArrayHasKey('days', $result['summary']);

		$this->assertSame(2, $result['summary']['total']);
		$this->assertSame(30, $result['summary']['days']);
	}

	/**
	 * @return void
	 */
	public function testGetHeatmapDataFieldWhitelist(): void {
		// Create a job
		$now = new DateTime();
		$queuedJob = $this->QueuedJobs->newEntity([
			'job_task' => 'Foo',
			'created' => $now,
			'completed' => $now,
		]);
		$this->QueuedJobs->saveOrFail($queuedJob);

		// Test with valid field
		$result = $this->QueuedJobs->getHeatmapData('completed', 30);
		$this->assertSame(1, $result['summary']['total']);

		// Test with invalid field (should fall back to 'created')
		$result = $this->QueuedJobs->getHeatmapData('invalid_field', 30);
		$this->assertSame(1, $result['summary']['total']);
	}

	/**
	 * Test that Queue.Job.created event is fired when a job is created.
	 *
	 * @return void
	 */
	public function testJobCreatedEventFired(): void {
		$eventList = new EventList();
		EventManager::instance()->setEventList($eventList);

		$this->QueuedJobs->createJob('Queue.Example', ['test' => 'data']);

		$this->assertEventFired('Queue.Job.created');
	}

	/**
	 * Helper method for skipping tests that need a real connection.
	 *
	 * @return void
	 */
	protected function _needsConnection() {
		$config = ConnectionManager::getConfig('test');
		$skip = !str_contains((string)$config['driver'], 'Mysql') && !str_contains((string)$config['driver'], 'Postgres');
		$this->skipIf($skip, 'Only Mysql/Postgres is working yet for this.');
	}

	public function testFailedStatusWithNullTaskName(): void {
		$job = new QueuedJob(['job_task' => null]);
		$this->assertSame('requeued', $this->QueuedJobs->getFailedStatus($job, []));
	}

	public function testFailedStatusWithoutTaskName(): void {
		$job = new QueuedJob();

		$this->assertSame('requeued', $this->QueuedJobs->getFailedStatus($job, []));
	}

}
