@extends('core.cms_frame_base_setting')

@section("core.cms_frame_edit_tab_$frame->id")
    @include('plugins.user.yuyuquizzes.quizzes_frame_edit_tab')
@endsection

@section("plugin_setting_$frame->id")
    @include('plugins.common.errors_form_line')
    @include('plugins.user.yuyuquizzes.default.quizzes_shared_warning')

    @php($route = '/plugin/yuyuquizzes/')
    @php($suffix = "/{$page->id}/{$frame->id}/{$quiz->id}")

    <h2 class="h5">所見のCSV登録</h2>
    <p>{{ $quiz->title }}</p>
    @if (session('quiz_feedback_saved'))
        <div class="alert alert-success" role="status">{{ session('quiz_feedback_saved') }}</div>
    @endif
    <p>保存済みの設定をCSVでダウンロードし、所見を編集して取り込みます。全体とカテゴリーは、行を複製して下限点を追加できます。既存の所見を消す場合は操作欄に「削除」と入力します。</p>
    <p>対象IDと照合キーはそのままにし、UTF-8のCSVとして保存してください。所見欄を空欄にした行は、既存の所見を保持します。</p>
    <p><a class="btn btn-outline-primary" href="{{ url('/download' . $route . 'downloadFeedbackCsv' . $suffix) }}">所見CSVをダウンロード</a></p>
    <form action="{{ url('/redirect' . $route . 'previewFeedbackCsv' . $suffix) }}" method="POST" enctype="multipart/form-data">
        {{ csrf_field() }}
        <label for="feedback-csv-{{ $frame->id }}">編集したCSV</label>
        <input id="feedback-csv-{{ $frame->id }}" type="file" name="feedback_csv"
               class="form-control mb-2" accept=".csv,text/csv" required>
        <button class="btn btn-primary" type="submit">取り込み内容を確認</button>
    </form>

    @if ($preview !== null)
        <h3 class="h5 mt-4">取り込む変更</h3>
        @if (!$preview)
            <p>反映する変更はありません。</p>
        @else
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead><tr><th>CSV行</th><th>対象</th><th>下限点</th><th>操作</th><th>変更前</th><th>変更後</th></tr></thead>
                    <tbody>
                        @foreach ($preview as $change)
                            <tr>
                                <td>{{ $change['line'] }}</td>
                                <td>{{ $change['label'] }}</td>
                                <td>{{ $change['minimum'] }}</td>
                                <td>{{ $change['operation'] }}</td>
                                <td class="text-break">{{ $change['before'] }}</td>
                                <td class="text-break">{{ $change['after'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <form action="{{ url('/redirect' . $route . 'saveFeedbackCsv' . $suffix) }}" method="POST">
                {{ csrf_field() }}
                <input type="hidden" name="preview_token" value="{{ $preview_token }}">
                <button class="btn btn-primary" type="submit">この内容で所見を保存</button>
            </form>
        @endif
    @endif
    <a class="btn btn-link mt-3" href="{{ url($route . 'editQuizSettings' . $suffix) }}">小テスト設定に戻る</a>
@endsection
